<script setup>
import { computed } from 'vue';

/** Paso 2: qué columna rellena cada hueco del diseño y cuál da nombre a cada diseño. */
const mapping = defineModel('mapping', { type: Object, required: true });
const props = defineProps({
    slots: { type: Array, required: true },
    table: { type: Object, required: true },
    pages: { type: Number, required: true },
    images: { type: Object, required: true },
    name: { type: String, required: true },
});
const KINDS = { field: 'Campo', text: 'Texto', image: 'Imagen' };
const first = computed(() => Object.fromEntries(props.table.columns.map((column, index) => [column, props.table.rows[0][index]])));
const sample = (column) => (first.value[column] ? (props.images[first.value[column]] ?? first.value[column]) : 'vacía');
const choose = (key, column) => (mapping.value = { ...mapping.value, slots: { ...mapping.value.slots, [key]: column } });
</script>

<template>
    <div class="space-y-6">
        <ul class="divide-y divide-border-subtle rounded-xl border border-border">
            <li
                v-for="slot in slots"
                :key="slot.key"
                class="grid gap-3 p-4 sm:grid-cols-2 sm:items-start"
                data-testid="bulk-slot"
            >
                <div class="min-w-0">
                    <label
                        :for="`bulk-${slot.key}`"
                        class="wrap-break-word text-sm font-medium text-foreground-strong"
                        >{{
                        slot.label
                        }}</label
                    >
                    <p class="mt-0.5 text-xs text-foreground-muted"
                        >{{ KINDS[slot.kind] }}<template v-if="pages > 1"> · página {{ slot.page }}</template
                        ><template v-if="slot.kind === 'text' && slot.sample && slot.sample !== slot.label">
                            · ahora dice «{{ slot.sample }}»</template
                        ></p
                    >
                </div>
                <div class="min-w-0">
                    <select
                        :id="`bulk-${slot.key}`"
                        class="field"
                        :value="mapping.slots[slot.key]"
                        :aria-describedby="`bulk-${slot.key}-sample`"
                        @change="choose(slot.key, $event.target.value)"
                    >
                        <option value="">{{ slot.kind === 'field' ? 'Elige una columna' : 'Dejar como está' }}</option>
                        <option v-for="column in table.columns" :key="column" :value="column">{{ column }}</option>
                    </select>
                    <p
                        :id="`bulk-${slot.key}-sample`"
                        class="mt-1 line-clamp-2 wrap-break-word text-xs text-foreground-subtle"
                        >{{
                        mapping.slots[slot.key]
                            ? `En la primera fila: ${sample(mapping.slots[slot.key])}`
                            : slot.kind === 'field'
                              ? 'Este campo necesita un valor en cada diseño.'
                              : 'Será igual en todos los diseños.'
                        }}</p
                    >
                </div>
            </li>
        </ul>
        <div class="max-w-md">
            <label for="bulk-name-column" class="text-sm font-medium text-foreground">Nombre de cada diseño</label>
            <select id="bulk-name-column" v-model="mapping.name_column" class="field mt-1">
                <option value="">Numerarlos: {{ name }} · 1, 2, 3…</option>
                <option v-for="column in table.columns" :key="column" :value="column">{{ column }}</option>
            </select>
        </div>
    </div>
</template>
