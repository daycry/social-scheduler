<script setup>
import { computed, reactive, watch } from 'vue';
import DocumentPreview from '@/Components/Studio/DocumentPreview.vue';
import BulkCellField from './BulkCellField.vue';
import { createDateFormatter } from '@/lib/format';
import { plural } from '@/Studio/bulk';

/** Paso 4: las tres primeras filas dibujadas de verdad y los problemas de cada fila, con su corrección al lado. */
const name = defineModel('name', { type: String, required: true });
const props = defineProps({
    preview: { type: Object, required: true },
    table: { type: Object, required: true },
    imageColumns: { type: Array, required: true },
    images: { type: Object, required: true },
    fonts: { type: Array, required: true },
    chartResources: { type: Object, required: true },
    brand: { type: Object, required: true },
    withDrafts: Boolean,
    busy: Boolean,
});
const emit = defineEmits(['fix', 'remove', 'picked']);
const date = computed(() => createDateFormatter(props.brand.timezone, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }, 'Sin fecha'));
const problems = computed(() =>
    props.preview.rows
        .filter((row) => row.problems.length)
        .map((row) => ({ ...row, columns: [...new Set(row.problems.map(({ column }) => column).filter((column) => column !== null))] })),
);
const ready = computed(() => props.preview.rows.filter((row) => !row.problems.length));

// Lo escrito en cada celda hasta que se guarda. Cada revisión nueva parte de la tabla ya corregida.
const edits = reactive({});
const cell = (position, column) => props.table.rows[position - 1][props.table.columns.indexOf(column)];
watch(
    problems,
    (rows) => {
        for (const position of Object.keys(edits)) delete edits[position];
        for (const { position, columns } of rows) edits[position] = Object.fromEntries(columns.map((column) => [column, cell(position, column)]));
    },
    { immediate: true },
);
const changed = ({ position, columns }) => columns.some((column) => edits[position][column] !== cell(position, column));
</script>

<template>
    <div class="space-y-8">
        <section aria-labelledby="bulk-previews-title">
            <h3 id="bulk-previews-title" class="text-sm font-semibold text-foreground-strong">Así quedarán</h3>
            <ul
                v-if="preview.previews.length"
                class="mt-3 grid grid-cols-1 gap-4 min-[360px]:grid-cols-2 lg:grid-cols-3"
            >
                <li v-for="row in preview.previews" :key="row.position" class="min-w-0" data-testid="bulk-preview">
                    <DocumentPreview
                        :document="row.document"
                        :label="`Vista previa de ${row.name}`"
                        :assets="preview.assets"
                        :fonts="fonts"
                        :chart-resources="chartResources"
                    />
                    <p class="mt-2 truncate text-sm font-medium">{{ row.name }}</p>
                    <p class="text-xs text-foreground-muted"
                        >Fila
                        {{ row.position
                        }}<template v-if="preview.design.pages > 1">
                            · página 1 de {{ preview.design.pages }}</template
                        ></p
                    >
                </li>
            </ul>
            <p v-else class="mt-2 text-sm text-foreground-muted"
                >Todavía no hay ninguna fila lista. Corrige las de abajo para ver cómo quedan.</p
            >
            <p
                v-if="ready.length > preview.previews.length && preview.previews.length"
                class="mt-3 text-xs text-foreground-subtle"
                >Se muestran las {{ preview.previews.length }} primeras de {{ ready.length }}.</p
            >
        </section>

        <section v-if="problems.length" aria-labelledby="bulk-problems-title" data-testid="bulk-problems">
            <h3 id="bulk-problems-title" class="text-sm font-semibold text-foreground-strong"
                >{{ plural(problems.length, 'fila necesita', 'filas necesitan') }} un cambio</h3
            >
            <ul class="mt-3 space-y-3">
                <li
                    v-for="row in problems"
                    :key="row.position"
                    class="rounded-xl border border-warning-border bg-warning-soft p-4"
                    :data-testid="`bulk-problem-${row.position}`"
                >
                    <form
                        class="space-y-3"
                        :aria-label="`Corregir la fila ${row.position}`"
                        @submit.prevent="emit('fix', row.position, { ...edits[row.position] })"
                    >
                        <div class="text-sm text-warning-ink">
                            <p class="break-words font-medium">Fila {{ row.position }} · {{ row.name }}</p>
                            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                                <li v-for="problem in row.problems" :key="problem.message" class="break-words">{{
                                    problem.message
                                }}</li>
                            </ul>
                        </div>
                        <div v-if="edits[row.position]" class="grid gap-3 sm:grid-cols-2">
                            <BulkCellField
                                v-for="column in row.columns"
                                :key="column"
                                v-model="edits[row.position][column]"
                                :label="column"
                                :context="`fila ${row.position}`"
                                :image="imageColumns.includes(column)"
                                :brand-id="brand.id"
                                :images="images"
                                @picked="emit('picked', $event)"
                            />
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-if="row.columns.length"
                                type="submit"
                                class="btn-secondary"
                                :disabled="busy || !edits[row.position] || !changed(row)"
                                >Guardar corrección</button
                            >
                            <button
                                v-if="preview.rows.length > 1"
                                type="button"
                                class="btn-danger-outline"
                                :disabled="busy"
                                :aria-label="`Quitar la fila ${row.position}`"
                                @click="emit('remove', row.position)"
                                >Quitar fila</button
                            >
                        </div>
                    </form>
                </li>
            </ul>
        </section>

        <details v-if="ready.length" class="rounded-xl border border-border">
            <summary class="cursor-pointer px-4 py-3 text-sm font-medium">{{
                plural(ready.length, 'fila lista', 'filas listas')
            }}</summary>
            <ol
                class="max-h-80 divide-y divide-border-subtle overflow-y-auto border-t border-border-subtle text-sm"
                tabindex="0"
                aria-label="Filas listas"
            >
                <li
                    v-for="row in ready"
                    :key="row.position"
                    class="flex flex-wrap justify-between gap-x-4 gap-y-1 px-4 py-2"
                >
                    <span class="min-w-0 break-words">{{ row.position }}. {{ row.name }}</span>
                    <span v-if="withDrafts" class="text-foreground-muted">{{ date(row.scheduled_at) }}</span>
                </li>
            </ol>
        </details>

        <div class="max-w-md">
            <label for="bulk-name" class="text-sm font-semibold text-foreground-strong">Nombre del lote</label>
            <input id="bulk-name" v-model="name" maxlength="255" class="field mt-1" aria-describedby="bulk-name-help" />
            <p id="bulk-name-help" class="mt-1 text-xs text-foreground-subtle"
                >Los diseños se guardan en una carpeta nueva con este nombre.</p
            >
        </div>
    </div>
</template>
