<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { createDatasetClient } from '@/Studio/dataset-client';
import { cellText, createDatasetAssembler } from '@/Studio/dataset-table';
import { plural } from '@/Studio/bulk';

const props = defineProps({ brandId: { type: String, required: true }, limits: { type: Object, required: true } });
const emit = defineEmits(['select']);
const client = createDatasetClient({ createAssembler: createDatasetAssembler });
const requests = new AbortController();
const datasets = ref([]);
const page = ref({ current_page: 0, last_page: 1 });
const busy = ref(false);
const loading = ref(null); // tabla que se está leyendo
const error = ref('');

const attempt = async (work) => {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await work();
    } catch (failure) {
        if (!requests.signal.aborted) error.value = failure.message;
    } finally {
        busy.value = false;
        loading.value = null;
    }
};
const more = () =>
    attempt(async () => {
        const result = await client.list(props.brandId, { page: page.value.current_page + 1, signal: requests.signal });
        datasets.value = [...datasets.value, ...result.datasets];
        page.value = result.pagination;
    });
const choose = (dataset) =>
    attempt(async () => {
        loading.value = dataset.id;
        const { table } = await client.load(props.brandId, dataset.id, dataset.revision, { signal: requests.signal });
        emit('select', { columns: table.columns.map(({ label }) => label), rows: table.rows.map(({ values }) => values.map(cellText)) });
    });
onMounted(more);
onBeforeUnmount(() => requests.abort());
</script>

<template>
    <div class="space-y-3">
        <p v-if="error" role="alert" class="text-sm text-danger">{{ error }}</p>
        <p v-if="busy && !loading" role="status" class="text-sm text-foreground-muted">Cargando tablas…</p>
        <p v-else-if="!datasets.length && !error" class="text-sm text-foreground-muted"
            >Esta marca todavía no tiene tablas. Pega las celdas o sube un CSV.</p
        >
        <ul v-if="datasets.length" class="space-y-2">
            <li v-for="dataset in datasets" :key="dataset.id">
                <button
                    type="button"
                    class="flex w-full flex-wrap items-center justify-between gap-2 rounded-xl border border-border p-3 text-left hover:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-60"
                    :disabled="busy || dataset.row_count > limits.rows || dataset.row_count === 0"
                    @click="choose(dataset)"
                >
                    <span class="min-w-0 wrap-break-word text-sm font-medium">{{ dataset.name }}</span>
                    <span class="text-xs text-foreground-muted">{{
                        loading === dataset.id
                            ? 'Leyendo…'
                            : `${plural(dataset.row_count, 'fila', 'filas')}${dataset.row_count > limits.rows ? ` · un lote admite ${limits.rows}` : ''}`
                    }}</span>
                </button>
            </li>
        </ul>
        <button
            v-if="page.current_page < page.last_page && datasets.length"
            type="button"
            class="btn-secondary"
            :disabled="busy"
            @click="more"
            >Ver más tablas</button
        >
        <button v-else-if="error && !datasets.length" type="button" class="btn-secondary" :disabled="busy" @click="more"
            >Reintentar</button
        >
    </div>
</template>
