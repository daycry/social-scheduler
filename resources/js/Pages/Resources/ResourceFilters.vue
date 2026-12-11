<script setup>
defineProps({ filters: Object, active: Boolean });
const emit = defineEmits(['change', 'reset']);
</script>
<template>
    <div class="card space-y-3 p-3">
        <div class="block text-sm font-medium"
            ><label for="resource-search">Buscar por nombre</label>
            <input
                id="resource-search"
                type="search"
                maxlength="150"
                class="field mt-1 w-full"
                :value="filters.search"
                @input="emit('change','search',$event.target.value)"
            />
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-0 flex-1 text-sm"
                ><label for="resource-kind">Tipo</label>
                <select
                    id="resource-kind"
                    class="field block w-full"
                    :value="filters.kind"
                    @change="emit('change','kind',$event.target.value)"
                >
                    <option value="">Todos</option
                    ><option value="image">Imagen</option
                    ><option value="video">Vídeo</option
                    ><option value="audio">Audio</option
                    ><option value="pdf">Documento</option>
                </select>
            </div>
            <div class="min-w-0 flex-1 text-sm"
                ><label for="resource-sort">Orden</label>
                <select
                    id="resource-sort"
                    class="field block w-full"
                    :value="filters.sort || 'recent'"
                    @change="emit('change','sort',$event.target.value)"
                >
                    <option value="recent">Recientes</option
                    ><option value="name">Nombre</option>
                </select>
            </div>
        </div>
        <details
            ><summary class="cursor-pointer font-medium">Más filtros</summary>
            <div class="mt-3 grid min-w-0 gap-3 sm:grid-cols-2">
                <div
                    v-for="[key,label,type] in [['date_from','Desde','date'],['date_to','Hasta','date'],['min_size','Tamaño mínimo (bytes)','number'],['max_size','Tamaño máximo (bytes)','number']]"
                    :key="key"
                    class="min-w-0 text-sm"
                    ><label :for="'resource-' + key">{{ label }}</label>
                    <input
                        :id="'resource-' + key"
                        :type="type"
                        :min="type === 'number' ? 0 : undefined"
                        class="field block w-full min-w-0"
                        :value="filters[key]"
                        @input="emit('change',key,$event.target.value)"
                    />
                </div>
                <div
                    ><input
                        id="resource-unused"
                        type="checkbox"
                        :checked="!!filters.unused"
                        @change="emit('change','unused',$event.target.checked ? '1' : '')"
                    />
                    <label for="resource-unused">Sin usar</label></div
                >
                <div
                    ><input
                        id="resource-origin"
                        type="checkbox"
                        :checked="!!filters.origin"
                        @change="emit('change','origin',$event.target.checked ? 'export' : '')"
                    />
                    <label for="resource-origin">Origen: exportación</label></div
                >
            </div>
        </details>
        <button v-if="active" class="link text-sm" @click="emit('reset')">Limpiar filtros</button>
    </div>
</template>
