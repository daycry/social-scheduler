<script setup>
import { computed, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import StatusBadge from '@/Components/StatusBadge.vue';
import FormField from '@/Components/FormField.vue';
import BulkCellField from './BulkCellField.vue';
import { createDateFormatter } from '@/lib/format';
import { correction, usedColumns } from '@/Studio/bulk';

/** Una fila del lote: su estado, su motivo, lo que ha creado y, si falló, la corrección. */
const props = defineProps({
    item: { type: Object, required: true },
    run: { type: Object, required: true },
    busy: Boolean,
});
const emit = defineEmits(['retry']);
const STATUS = {
    pending: { style: 'borrador', label: 'Pendiente' },
    exporting: { style: 'procesando', label: 'Creando' },
    ready: { style: 'publicada', label: 'Lista' },
    failed: { style: 'fallida', label: 'Fallida' },
    cancelled: { style: 'desconectada', label: 'Cancelada' },
};
const date = computed(() => createDateFormatter(props.run.timezone, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }));
const canRetry = computed(() => ['failed', 'cancelled'].includes(props.item.status));
const editing = ref(false);
const values = ref({});
const images = ref({});
const scheduledAt = ref('');
let original = '';

const columns = computed(() => usedColumns(props.run));
/** Con cadencia o días de la semana la fecha es de la fila; con una columna se corrige en su celda. */
const movesDate = computed(() => Boolean(props.run.publication?.schedule) && props.run.publication.schedule.mode !== 'column');
const wall = (iso) => {
    if (!iso) return '';
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', { timeZone: props.run.timezone ?? 'UTC', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
            .formatToParts(new Date(iso))
            .map(({ type, value }) => [type, value]),
    );
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
};
const edit = () => {
    values.value = Object.fromEntries(columns.value.map((column) => [column, props.item.values[props.run.columns.indexOf(column)]]));
    original = wall(props.item.scheduled_at);
    scheduledAt.value = original;
    editing.value = true;
};
const save = () => {
    emit('retry', correction(props.item, props.run.columns, { values: values.value, scheduled_at: movesDate.value ? scheduledAt.value : '' }, original), () => (editing.value = false));
};
</script>

<template>
    <li class="space-y-3 p-4" :data-testid="`bulk-item-${item.position}`">
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
            <div class="min-w-0 flex-1 basis-56">
                <p class="wrap-break-word text-sm font-medium text-foreground-strong"
                    ><span class="text-foreground-subtle">{{ item.position }}.</span> {{ item.name }}</p
                >
                <p v-if="item.scheduled_at" class="mt-0.5 text-xs text-foreground-muted"
                    >Fecha propuesta: {{ date(item.scheduled_at) }}</p
                >
            </div>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <Link
                    v-if="item.design_id"
                    :href="route('studio.designs.edit', item.design_id)"
                    class="link"
                    :aria-label="`Abrir el diseño de ${item.name}`"
                    >Diseño</Link
                >
                <Link
                    v-if="item.post_id"
                    :href="route('posts.edit', item.post_id)"
                    class="link"
                    :aria-label="`Abrir el borrador de ${item.name}`"
                    >Borrador</Link
                >
                <StatusBadge :status="STATUS[item.status].style" :label="STATUS[item.status].label" />
            </div>
        </div>
        <p v-if="item.error" class="wrap-break-word text-sm text-danger">{{ item.error }}</p>
        <div v-if="canRetry && !editing" class="flex flex-wrap gap-2">
            <button
                type="button"
                class="btn-tool"
                :disabled="busy"
                :aria-label="`Reintentar la fila ${item.position}`"
                @click="emit('retry', { id: item.id })"
                >Reintentar</button
            >
            <button
                type="button"
                class="btn-tool"
                :disabled="busy"
                :aria-label="`Corregir la fila ${item.position}`"
                @click="edit"
                >Corregir</button
            >
        </div>
        <form
            v-else-if="canRetry"
            class="space-y-3 rounded-xl bg-surface-hover p-4"
            :aria-label="`Corregir la fila ${item.position}`"
            @submit.prevent="save"
        >
            <div class="grid gap-3 sm:grid-cols-2">
                <BulkCellField
                    v-for="column in columns"
                    :key="column"
                    v-model="values[column]"
                    :label="column"
                    :context="`fila ${item.position}`"
                    :image="run.image_columns.includes(column)"
                    :brand-id="run.brand_id"
                    :images="images"
                    @picked="images = { ...images, [$event.id]: $event.name }"
                />
                <div v-if="movesDate">
                    <FormField v-slot="{ control }">
                        <label :for="control.id" class="block text-sm font-medium text-foreground"
                            >Fecha propuesta<span class="sr-only">, fila {{ item.position }}</span></label
                        >
                        <input v-bind="control" v-model="scheduledAt" type="datetime-local" class="field mt-1" />
                    </FormField>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn-primary" :disabled="busy">Guardar y reintentar</button>
                <button type="button" class="btn-secondary" :disabled="busy" @click="editing = false">Cancelar</button>
            </div>
        </form>
    </li>
</template>
