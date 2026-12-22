<script setup>
import { computed } from 'vue';
import BulkCellField from './BulkCellField.vue';
import { fixableColumns, unsavedRows } from '@/Studio/bulk';

/** Una fila con problemas o avisos y sus celdas para corregirla ahí mismo. */
const props = defineProps({
    row: { type: Object, required: true },
    table: { type: Object, required: true },
    edits: { type: Object, required: true },
    imageColumns: { type: Array, required: true },
    images: { type: Object, required: true },
    brandId: { type: String, required: true },
    removable: Boolean,
    busy: Boolean,
});
const emit = defineEmits(['edit', 'fix', 'remove', 'picked']);
const columns = computed(() => fixableColumns(props.row));
const value = (column) => props.edits[props.row.position]?.[column] ?? props.table.rows[props.row.position - 1][props.table.columns.indexOf(column)];
const unsaved = computed(() => unsavedRows(props.edits, props.table).includes(props.row.position));
</script>

<template>
    <li
        class="rounded-xl border border-warning-border bg-warning-soft p-4"
        :data-testid="`bulk-problem-${row.position}`"
    >
        <form class="space-y-3" :aria-label="`Corregir la fila ${row.position}`" @submit.prevent="emit('fix')">
            <div class="text-sm text-warning-ink">
                <p class="wrap-break-word font-medium">Fila {{ row.position }} · {{ row.name }}</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5">
                    <li
                        v-for="problem in [...row.problems, ...row.warnings]"
                        :key="problem.message"
                        class="wrap-break-word"
                        >{{ problem.message }}</li
                    >
                </ul>
            </div>
            <div v-if="columns.length" class="grid gap-3 sm:grid-cols-2">
                <BulkCellField
                    v-for="column in columns"
                    :key="column"
                    :model-value="value(column)"
                    :label="column"
                    :context="`fila ${row.position}`"
                    :image="imageColumns.includes(column)"
                    :brand-id="brandId"
                    :images="images"
                    @update:model-value="emit('edit', column, $event)"
                    @picked="emit('picked', $event)"
                />
            </div>
            <div class="flex flex-wrap gap-2">
                <button v-if="columns.length" type="submit" class="btn-secondary" :disabled="busy || !unsaved"
                    >Guardar corrección</button
                >
                <button
                    v-if="removable"
                    type="button"
                    class="btn-danger-outline"
                    :disabled="busy"
                    :aria-label="`Quitar la fila ${row.position}`"
                    @click="emit('remove')"
                    >Quitar fila</button
                >
            </div>
        </form>
    </li>
</template>
