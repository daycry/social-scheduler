<script setup>
import { ref } from 'vue';
import Dropdown from '@/Components/Dropdown.vue';
import Icon from '@/Components/Icon.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import { formatBytes, formatDuration, kindLabels } from '@/lib/media';

defineProps({
    asset: Object,
    selected: Boolean,
    list: Boolean,
    linked: Boolean,
    busy: Boolean,
    /** Ruta de la carpeta, cuando el resultado puede venir de cualquiera. */
    location: String,
});
// `event` lleva el botón que abre cada diálogo, para devolverle el foco: desde el menú, el que lo despliega.
const emit = defineEmits(['toggle', 'open', 'edit', 'batch']);
const actions = ref(null);
</script>
<template>
    <li
        class="card group relative min-w-0 select-none"
        :class="[list ? 'flex items-center gap-3 p-2' : 'p-2', selected ? 'bg-accent-soft ring-2 ring-accent' : '']"
    >
        <button
            :id="'select-' + asset.id"
            type="button"
            class="grid h-11 w-11 shrink-0 place-items-center"
            :class="list ? '' : 'absolute left-1 top-1 z-10'"
            :aria-label="'Seleccionar ' + asset.name"
            :aria-pressed="selected"
            @click="emit('toggle', $event)"
        >
            <span
                class="grid h-6 w-6 place-items-center rounded-sm border-2 shadow-xs"
                :class="selected ? 'border-accent bg-accent-fill text-on-accent' : 'border-control-border bg-surface text-transparent'"
                ><Icon name="check" class="h-4 w-4"
            /></span>
        </button>
        <MediaThumbnail :asset="asset" resource plain square :class="list ? 'w-14 shrink-0' : ''" />
        <div class="flex min-w-0 items-start gap-1" :class="list ? 'flex-1' : 'mt-2'">
            <div class="min-w-0 flex-1">
                <button
                    type="button"
                    class="line-clamp-2 min-h-6 max-w-full wrap-break-word text-left text-sm font-medium text-foreground-strong hover:underline"
                    :title="asset.name"
                    @click="emit('open', $event)"
                    >{{ asset.name }}</button
                >
                <p class="text-xs text-foreground-secondary"
                    >{{ kindLabels[asset.kind]
                    }}<template v-if="asset.duration != null"> · {{ formatDuration(asset.duration) }}</template> ·
                    {{ formatBytes(asset.size) }}</p
                >
                <p v-if="location" class="wrap-break-word text-xs text-foreground-muted">{{ location }}</p>
            </div>
            <!-- En pantallas estrechas las mismas acciones están en el detalle, que se abre con el nombre. -->
            <Dropdown data-actions class="hidden shrink-0 sm:block">
                <template #trigger="{ open }">
                    <button
                        ref="actions"
                        type="button"
                        class="grid h-9 w-9 place-items-center rounded-lg text-foreground-secondary hover:bg-surface-hover"
                        :aria-label="'Acciones de ' + asset.name"
                        :aria-expanded="open"
                        ><Icon name="more" class="h-5 w-5"
                    /></button>
                </template>
                <template #content>
                    <button type="button" class="dropdown-item" @click="emit('open', { currentTarget: actions })"
                        >Ver detalle</button
                    >
                    <a v-if="asset.download_url" :href="asset.download_url" download class="dropdown-item">Descargar</a>
                    <template v-if="linked">
                        <button
                            type="button"
                            class="dropdown-item"
                            :disabled="busy"
                            @click="emit('edit', 'move_media', { currentTarget: actions })"
                            >Mover a…</button
                        >
                        <button
                            type="button"
                            class="dropdown-item"
                            :disabled="busy"
                            @click="emit('edit', 'rename_media', { currentTarget: actions })"
                            >Renombrar</button
                        >
                        <button
                            type="button"
                            class="dropdown-item"
                            :disabled="busy"
                            @click="emit('batch', 'unlink', { currentTarget: actions })"
                            >Quitar de esta marca</button
                        >
                    </template>
                    <button
                        v-else
                        type="button"
                        class="dropdown-item"
                        :disabled="busy"
                        @click="emit('batch', 'attach', { currentTarget: actions })"
                        >Añadir a esta marca</button
                    >
                    <button
                        type="button"
                        class="dropdown-item text-danger"
                        :disabled="busy"
                        @click="emit('batch', 'delete', { currentTarget: actions })"
                        >Borrar el archivo</button
                    >
                </template>
            </Dropdown>
        </div>
    </li>
</template>
