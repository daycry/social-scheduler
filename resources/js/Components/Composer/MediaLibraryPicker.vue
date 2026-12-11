<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import BaseDialog from '@/Components/BaseDialog.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import { useResourcePage } from '@/Composables/useResourcePage';

const props = defineProps({
    brandId: String,
    selectedIds: Array,
    returnFocusTo: Object,
    filterAsset: Function,
    emptyMessage: { type: String, default: 'La marca todavía no tiene imágenes ni vídeos en Recursos.' },
});
const emit = defineEmits(['select', 'close']);
const query = ref('');
const searchInput = ref(null);
const { assets, loading, error, cursor, refresh, more, abort } = useResourcePage(
    () => route('brands.resources.index', props.brandId),
    () => ({
        scope: 'picker',
        ...(props.filterAsset ? { kind: 'image' } : {}),
        ...(query.value.trim() ? { search: query.value.trim() } : {}),
    }),
);

const visibleAssets = computed(() => {
    return assets.value.filter(
        (asset) =>
            ['image', 'video'].includes(asset.kind) &&
            (!props.filterAsset || props.filterAsset(asset)),
    );
});

function retry() {
    searchInput.value?.focus();
    return cursor.value ? more() : refresh();
}

let timer;
function searchChanged() {
    clearTimeout(timer);
    abort();
    cursor.value = null;
    loading.value = true;
    timer = setTimeout(() => refresh(true), 200);
}
onMounted(refresh);
onBeforeUnmount(() => {
    clearTimeout(timer);
    abort();
});
</script>

<template>
    <BaseDialog
        open
        :return-focus-to="returnFocusTo"
        aria-labelledby="media-library-title"
        class="m-auto w-[calc(100vw_-_2rem)] max-w-2xl rounded-lg border-0 bg-surface p-5 shadow-xl backdrop:bg-overlay-strong/50"
        @close="emit('close')"
    >
        <header class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h2 id="media-library-title" class="text-lg font-semibold text-foreground-strong">Elegir de Recursos</h2>
            <button type="button" class="btn-secondary" @click="emit('close')">Cerrar Recursos</button>
        </header>
        <label for="media-library-search" class="mb-1 block text-sm font-medium">Buscar archivos</label>
        <input
            id="media-library-search"
            ref="searchInput"
            v-model="query"
            @input="searchChanged"
            data-dialog-initial-focus
            type="search"
            class="field w-full"
        />
        <p v-if="loading && !assets.length" role="status" class="mt-3 text-sm text-foreground-muted"
            >Cargando archivos…</p
        >
        <div v-else-if="error" class="mt-3">
            <p role="alert" class="text-sm text-danger">{{ error }}</p>
            <button type="button" class="btn-secondary mt-2" @click="retry">Reintentar</button>
        </div>
        <p v-else-if="!visibleAssets.length" role="status" class="mt-3 text-sm text-foreground-muted">
            {{ query ? 'No hay archivos con ese nombre.' : emptyMessage }}
        </p>
        <ul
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
                    :disabled="selectedIds.includes(asset.id)"
                    class="w-full overflow-hidden rounded-lg border border-control-border text-left disabled:opacity-60"
                    @click="emit('select', asset)"
                >
                    <MediaThumbnail :asset="asset" resource class="w-full" />
                    <span class="block break-words p-2 text-sm">{{ asset.name }}</span>
                </button>
            </li>
        </ul>
        <button v-if="cursor" type="button" class="btn-secondary mt-3" :disabled="loading" @click="more"
            >Cargar más</button
        >
    </BaseDialog>
</template>
