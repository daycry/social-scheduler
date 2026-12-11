<script setup>
import { useId } from 'vue';
const fieldId = useId();
defineProps({ filters: Object, active: Boolean, kinds: Array, searchLabel: String, initialFocus: Boolean, shared: Boolean });
const emit = defineEmits(['change', 'reset']);
</script>
<template>
    <div class="card space-y-3 p-3">
        <div class="block text-sm font-medium"
            ><label :for="fieldId + '-search'">{{searchLabel || 'Buscar por nombre'}}</label>
            <input
                :id="fieldId + '-search'"
                :data-dialog-initial-focus="initialFocus || undefined"
                type="search"
                maxlength="150"
                class="field mt-1 w-full"
                :value="filters.search"
                @input="emit('change','search',$event.target.value)"
            />
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-0 flex-1 text-sm"
                ><label :for="fieldId + '-kind'">Tipo</label>
                <select
                    :id="fieldId + '-kind'"
                    class="field block w-full"
                    :value="filters.kind"
                    @change="emit('change','kind',$event.target.value)"
                >
                    <option v-if="kinds?.length !== 1" value="">Todos</option
                    ><option v-if="!kinds || kinds.includes('image')" value="image">Imagen</option
                    ><option v-if="!kinds || kinds.includes('video')" value="video">Vídeo</option
                    ><option v-if="!kinds || kinds.includes('audio')" value="audio">Audio</option
                    ><option v-if="!kinds || kinds.includes('pdf')" value="pdf">Documento</option>
                </select>
            </div>
            <div class="min-w-0 flex-1 text-sm"
                ><label :for="fieldId + '-sort'">Orden</label>
                <select
                    :id="fieldId + '-sort'"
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
                    ><label :for="fieldId + '-' + key">{{ label }}</label>
                    <input
                        :id="fieldId + '-' + key"
                        :type="type"
                        :min="type === 'number' ? 0 : undefined"
                        class="field block w-full min-w-0"
                        :value="filters[key]"
                        @input="emit('change',key,$event.target.value)"
                    />
                </div>
                <div v-if="!shared"
                    ><input
                        :id="fieldId + '-unused'"
                        type="checkbox"
                        :checked="!!filters.unused"
                        @change="emit('change','unused',$event.target.checked ? '1' : '')"
                    />
                    <label :for="fieldId + '-unused'">Sin usar</label></div
                >
                <div v-if="!shared"
                    ><input
                        :id="fieldId + '-origin'"
                        type="checkbox"
                        :checked="!!filters.origin"
                        @change="emit('change','origin',$event.target.checked ? 'export' : '')"
                    />
                    <label :for="fieldId + '-origin'">Origen: exportación</label></div
                >
            </div>
        </details>
        <button type="button" v-if="active" class="link text-sm" @click="emit('reset')">Limpiar filtros</button>
    </div>
</template>
