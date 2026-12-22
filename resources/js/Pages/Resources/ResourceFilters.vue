<script setup>
import { computed, ref, useId } from 'vue';

const props = defineProps({
    filters: Object,
    active: Boolean,
    kinds: Array,
    searchLabel: { type: String, default: 'Buscar por nombre' },
    initialFocus: Boolean,
    shared: Boolean,
    /** Nombre de la carpeta abierta: permite elegir entre buscar en ella o en toda la marca. */
    folder: String,
    everywhere: Boolean,
});
const emit = defineEmits(['change', 'reset', 'scope']);
const fieldId = useId();
const advanced = computed(() => ['date_from', 'date_to', 'min_size', 'max_size', 'unused', 'origin'].filter((key) => props.filters[key]).length);
const open = ref(advanced.value > 0);
const kindOptions = [['image', 'Imagen'], ['video', 'Vídeo'], ['audio', 'Audio'], ['pdf', 'Documento']];
const MB = 1048576;
const megabytes = (bytes) => (bytes === '' || bytes == null ? '' : Math.round((bytes / MB) * 100) / 100);
const bytes = (value) => (value === '' ? '' : Math.round(Number(value) * MB));
</script>
<template>
    <div class="flex flex-col gap-3 text-sm">
        <div class="flex flex-wrap items-center gap-2">
            <div class="min-w-0 flex-[3_1_12rem]">
                <label :for="fieldId + '-search'" class="sr-only">{{ searchLabel }}</label>
                <input
                    :id="fieldId + '-search'"
                    :data-dialog-initial-focus="initialFocus || undefined"
                    type="search"
                    maxlength="150"
                    class="field w-full"
                    :placeholder="searchLabel"
                    :value="filters.search"
                    @input="emit('change', 'search', $event.target.value)"
                />
            </div>
            <div class="min-w-0 flex-[1_1_9rem]">
                <label :for="fieldId + '-kind'" class="sr-only">Tipo</label>
                <select
                    :id="fieldId + '-kind'"
                    class="field w-full"
                    :value="filters.kind"
                    @change="emit('change', 'kind', $event.target.value)"
                >
                    <option v-if="kinds?.length !== 1" value="">Todos los tipos</option>
                    <option
                        v-for="[value, label] in kindOptions.filter(([value]) => !kinds || kinds.includes(value))"
                        :key="value"
                        :value="value"
                        >{{ label }}</option
                    >
                </select>
            </div>
            <div class="min-w-0 flex-[1_1_6rem]">
                <label :for="fieldId + '-sort'" class="sr-only">Orden</label>
                <select
                    :id="fieldId + '-sort'"
                    class="field w-full"
                    :value="filters.sort || 'recent'"
                    @change="emit('change', 'sort', $event.target.value)"
                >
                    <option value="recent">Recientes</option>
                    <option value="name">Nombre</option>
                </select>
            </div>
            <button
                type="button"
                class="btn-secondary shrink-0"
                :aria-expanded="open"
                :aria-controls="fieldId + '-more'"
                @click="open = !open"
                >Más filtros<span v-if="advanced"> ({{ advanced }})</span></button
            >
            <slot />
        </div>
        <div v-show="open" :id="fieldId + '-more'" class="card flex min-w-0 flex-wrap items-end gap-3 p-3">
            <div
                v-for="[key, label] in [['date_from', 'Desde'], ['date_to', 'Hasta']]"
                :key="key"
                class="min-w-0 flex-[1_1_8rem]"
            >
                <label :for="fieldId + '-' + key">{{ label }}</label>
                <input
                    :id="fieldId + '-' + key"
                    type="date"
                    class="field w-full min-w-0"
                    :value="filters[key]"
                    @input="emit('change', key, $event.target.value)"
                />
            </div>
            <div
                v-for="[key, label] in [['min_size', 'Tamaño mínimo (MB)'], ['max_size', 'Tamaño máximo (MB)']]"
                :key="key"
                class="min-w-0 flex-[1_1_8rem]"
            >
                <label :for="fieldId + '-' + key">{{ label }}</label>
                <input
                    :id="fieldId + '-' + key"
                    type="number"
                    min="0"
                    step="any"
                    class="field w-full min-w-0"
                    :value="megabytes(filters[key])"
                    @change="emit('change', key, bytes($event.target.value))"
                />
            </div>
            <div v-if="!shared" class="flex items-center gap-2 py-2">
                <input
                    :id="fieldId + '-unused'"
                    type="checkbox"
                    :checked="!!filters.unused"
                    @change="emit('change', 'unused', $event.target.checked ? '1' : '')"
                />
                <label :for="fieldId + '-unused'">Sin usar</label>
            </div>
            <div v-if="!shared" class="flex items-center gap-2 py-2">
                <input
                    :id="fieldId + '-origin'"
                    type="checkbox"
                    :checked="!!filters.origin"
                    @change="emit('change', 'origin', $event.target.checked ? 'export' : '')"
                />
                <label :for="fieldId + '-origin'">Exportado del Estudio</label>
            </div>
        </div>
        <div v-if="active" class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <div v-if="folder" role="group" aria-label="Dónde buscar" class="flex min-w-0 flex-wrap gap-2">
                <button type="button" class="btn-toggle" :aria-pressed="everywhere" @click="emit('scope', true)"
                    >En toda la marca</button
                >
                <button
                    type="button"
                    class="btn-toggle min-w-0 wrap-break-word"
                    :aria-pressed="!everywhere"
                    @click="emit('scope', false)"
                    >Solo en {{ folder }}</button
                >
            </div>
            <button type="button" class="link" @click="emit('reset')">Limpiar filtros</button>
        </div>
    </div>
</template>
