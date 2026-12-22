<script>
// La carpeta se recuerda entre aperturas del selector mientras dura la página.
const lastFolder = new Map();
</script>
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import FolderBranch from './FolderBranch.vue';
import ResourceFilters from './ResourceFilters.vue';
import ResourceUploadRows from './ResourceUploadRows.vue';
import Icon from '@/Components/Icon.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import { useResourceFilters } from '@/Composables/useResourceFilters';
import { useResourceTree } from '@/Composables/useResourceTree';
import { useResourcePage } from '@/Composables/useResourcePage';
import { mediaMime } from '@/lib/http';
import { count, resourceTypes } from '@/lib/media';
import { usePickerUploads } from '@/Composables/useResourceUploads';
import { useThumbnailPolling } from '@/Composables/useThumbnailPolling';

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
    /** Marca varios archivos y los entrega juntos, en el orden en que se eligieron. */
    multiple: Boolean,
});
const emit = defineEmits(['select', 'uploaded']);
const studio = computed(() => props.scope === 'studio');
const fixedKind = computed(() => props.kind || (props.filterAsset ? 'image' : null));
const kinds = computed(() => {
    if (fixedKind.value) return [fixedKind.value];
    return studio.value ? ['image', 'video', 'audio'] : ['image', 'video'];
});
const selected = ref((!props.readUrl && lastFolder.get(props.brandId)) || 'root');
const folders = ref([]);
const message = ref('');
const input = ref(null);
const { nodes, tree, expanded, focused, focusNode, keydown, toggle, folderName, path, reveal } = useResourceTree(folders, selected, select);
const { filters, active, everywhere, folder, parameters, change, reset, narrow } = useResourceFilters(selected);
const uploaded = new Set();
const { assets, cursor, loading, error, refresh, more, abort, search, updateThumbnails } = useResourcePage(
    () => props.readUrl || route('brands.resources.index', props.brandId),
    () => ({
        scope: props.scope,
        ...(fixedKind.value ? { context_kind: fixedKind.value } : {}),
        ...parameters.value,
    }),
    {},
    (result) => {
        if (result.folders) {
            folders.value = result.folders;
            reveal(selected.value);
        }
        for (const asset of assets.value) {
            if (uploaded.delete(asset.id)) emit('uploaded', asset);
        }
    },
    (failure) => {
        if (![404, 409].includes(failure.status) || !folder.value) return;
        lastFolder.delete(props.brandId);
        selected.value = focused.value = 'root';
        refresh();
    },
);
const visibleAssets = computed(() =>
    assets.value.filter(
        (asset) => kinds.value.includes(asset.kind) && (!props.filterAsset || props.filterAsset(asset)),
    ),
);
// El filtro propio de cada selector se aplica al recibir la página: si no deja ninguno, se pide la siguiente.
watch(loading, (busy) => {
    if (!busy && !error.value && cursor.value && !visibleAssets.value.length) more();
});
useThumbnailPolling(assets, updateThumbnails);
function select(id) {
    focusNode(id);
    const narrowed = active.value && everywhere.value;
    if (narrowed) narrow();
    if (selected.value === id && !narrowed) return;
    selected.value = id;
    lastFolder.set(props.brandId, id);
    refresh();
}
function filterChanged(key, value) {
    change(key, value);
    if (key === 'search') search();
    else refresh();
}
function resetFilters() {
    reset();
    refresh();
}
function searchIn(all) {
    everywhere.value = all;
    refresh();
}
const chosen = ref([]);
const added = (asset) => props.selectedIds.includes(asset.id);
const isChosen = (asset) => chosen.value.some((item) => item.id === asset.id);
function choose(asset) {
    if (!props.multiple) emit('select', asset);
    else if (isChosen(asset)) chosen.value = chosen.value.filter((item) => item.id !== asset.id);
    else chosen.value = [...chosen.value, asset];
}
function assetLabel(asset) {
    if (added(asset)) return asset.name + ', ya añadido';
    return (props.multiple ? 'Seleccionar ' : 'Añadir ') + asset.name;
}
const { rows, queue, detach, uploading } = usePickerUploads(
    props.brandId,
    (asset) => uploaded.add(asset.id),
    () => refresh(true, uploaded),
);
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
function scroll(event) {
    const { scrollTop, clientHeight, scrollHeight } = event.currentTarget;
    if (scrollTop + clientHeight >= scrollHeight - 16) more();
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
            :active="active"
            :kinds="kinds"
            :search-label="studio ? 'Buscar recursos' : 'Buscar archivos'"
            :shared="!!readUrl"
            :initial-focus="initialFocus"
            :folder="folder ? folderName(selected) : undefined"
            :everywhere="everywhere"
            @change="filterChanged"
            @reset="resetFilters"
            @scope="searchIn"
        />
        <div class="min-w-0" :class="studio ? 'space-y-3' : 'grid gap-4 md:grid-cols-[12rem_minmax(0,1fr)]'">
            <div v-if="!readUrl" class="min-w-0 space-y-3">
                <input
                    ref="input"
                    type="file"
                    multiple
                    tabindex="-1"
                    class="sr-only"
                    :aria-label="studio ? 'Subir recursos de marca' : 'Subir archivos a la carpeta'"
                    :accept="resourceTypes.filter((mime) => kinds.includes(mime.split('/')[0])).join(',')"
                    @change="upload"
                />
                <ul
                    ref="tree"
                    role="tree"
                    aria-label="Carpetas de Recursos"
                    class="overflow-y-auto"
                    :class="studio ? 'max-h-48' : 'max-h-48 md:max-h-96'"
                    @keydown="keydown"
                >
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
                <button type="button" class="btn-secondary w-full min-w-0" @click="input.click()"
                    ><Icon name="upload" class="h-4 w-4 shrink-0" /><span class="min-w-0 wrap-break-word"
                        >Subir a {{ folderName(selected) }}</span
                    ></button
                >
            </div>
            <div class="min-w-0 space-y-3">
                <ResourceUploadRows v-if="!readUrl" :rows="rows" :queue="queue" :folder-name="folderName" />
                <p v-if="message" role="alert" class="text-sm text-danger">{{ message }}</p>
                <p v-if="error" role="alert" class="text-sm text-danger"
                    >{{ error }}
                    <button type="button" class="link" @click="cursor ? more() : refresh()">Reintentar</button></p
                >
                <p v-else-if="loading" role="status" class="text-sm">Cargando archivos…</p>
                <p v-else-if="!visibleAssets.length" role="status" class="text-sm">{{
                    active ? 'Ningún archivo coincide con la búsqueda.' : emptyMessage || 'Esta carpeta está vacía.'
                }}</p>
                <ul
                    v-if="visibleAssets.length"
                    aria-label="Archivos de la carpeta"
                    class="grid gap-3"
                    :class="studio ? 'grid-cols-2 sm:grid-cols-4 xl:grid-cols-1' : 'max-h-[50vh] grid-cols-2 overflow-y-auto p-1 sm:grid-cols-3 lg:grid-cols-4'"
                    @scroll.passive="scroll"
                >
                    <li v-for="asset in visibleAssets" :key="asset.id" class="min-w-0">
                        <button
                            type="button"
                            :aria-label="assetLabel(asset)"
                            :aria-pressed="multiple ? isChosen(asset) : undefined"
                            :disabled="disabled || added(asset)"
                            class="relative w-full overflow-hidden rounded-lg border border-control-border p-2 text-left hover:bg-surface-hover disabled:opacity-60"
                            :class="isChosen(asset) ? 'bg-accent-soft ring-2 ring-accent' : ''"
                            @click="choose(asset)"
                        >
                            <span
                                v-if="isChosen(asset)"
                                aria-hidden="true"
                                class="absolute left-2 top-2 grid h-6 w-6 place-items-center rounded-full bg-accent-fill text-xs font-bold text-on-accent"
                                >{{ chosen.findIndex((item) => item.id === asset.id) + 1 }}</span
                            >
                            <MediaThumbnail :asset="asset" resource square class="w-full" />
                            <span
                                class="line-clamp-2 wrap-break-word text-sm"
                                :title="asset.name"
                                >{{ asset.name }}</span
                            >
                            <span
                                v-if="!readUrl && 'folder_id' in asset"
                                class="block wrap-break-word text-xs text-foreground-muted"
                                >{{
                                path(asset.folder_id ?? 'root')
                                }}</span
                            >
                        </button>
                        <slot name="actions" :asset="asset" />
                    </li>
                </ul>
                <button v-if="cursor" type="button" class="btn-secondary" :disabled="loading" @click="more"
                    >Cargar más</button
                >
            </div>
        </div>
        <div
            v-if="multiple"
            class="sticky -bottom-5 -mx-5 -mb-5 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-surface px-5 py-3"
        >
            <p role="status" class="min-w-0 basis-full text-sm text-foreground-secondary sm:flex-1 sm:basis-0">{{
                chosen.length ? count(chosen.length, 'archivo seleccionado', 'archivos seleccionados') : 'Elige uno o varios archivos.'
            }}</p>
            <button v-if="chosen.length" type="button" class="link text-sm" @click="chosen = []"
                >Limpiar selección</button
            >
            <button
                type="button"
                class="btn-primary"
                :disabled="disabled || !chosen.length"
                @click="emit('select', chosen)"
                >{{
                chosen.length ? 'Añadir ' + count(chosen.length, 'archivo', 'archivos') : 'Añadir'
                }}</button
            >
        </div>
    </div>
</template>
