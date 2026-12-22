<script setup>
/** Error e importaciones en curso o fallidas de `useMediaImports`. Con `folderName`, cada una dice su carpeta de destino. */
const props = defineProps({ imports: Object, folderName: Function });
const { error, items, cancel } = props.imports;

const percent = (item) => (item.total ? Math.min(100, Math.round((item.bytes / item.total) * 100)) : null);
const megabytes = (bytes) => `${(bytes / 1048576).toFixed(1)} MB`;
const place = (item) => (props.folderName ? ` en ${props.folderName(item.folder_id ?? 'root')}` : '');
</script>

<template>
    <div>
        <p
            id="media-import-error"
            role="alert"
            class="mt-1 text-sm text-danger"
            data-testid="media-import-error"
            >{{ error }}</p
        >

        <ul v-if="items.length" class="mt-2 space-y-2" aria-live="polite">
            <li
                v-for="item in items"
                :key="item.id"
                class="rounded-sm border border-border px-2 py-1 text-sm"
                data-testid="media-import-item"
            >
                <template v-if="item.status === 'pendiente' && !item.stalled">
                    <span class="break-all"
                        >Importando {{ item.name }}{{ place(item) }}…
                        <span
                            class="text-foreground-muted"
                            >{{ percent(item) !== null ? `${percent(item)} %` : megabytes(item.bytes) }}</span
                        >
                    </span>
                    <button
                        type="button"
                        class="ml-2 text-foreground-secondary underline"
                        :disabled="item.cancelling"
                        :aria-label="`Cancelar la importación de ${item.name}`"
                        @click="cancel(item)"
                        >Cancelar</button
                    >
                    <progress
                        class="mt-1 block h-2 w-full"
                        :aria-label="`Progreso de ${item.name}`"
                        :max="item.total || 100"
                        :value="item.total ? item.bytes : undefined"
                    />
                </template>
                <template v-else-if="item.stalled">
                    <span class="break-all text-danger" role="alert"
                        >La cola de importación no está procesando la descarga de {{ item.name }}. Inténtalo de nuevo
                        más tarde o descártala.</span
                    >
                    <button
                        type="button"
                        class="ml-2 text-foreground-secondary underline"
                        :disabled="item.cancelling"
                        @click="cancel(item)"
                        >Descartar</button
                    >
                </template>
                <template v-else>
                    <span class="break-all text-danger" role="alert"
                        >No se pudo importar {{ item.name }}: {{ item.error }}</span
                    >
                    <button
                        type="button"
                        class="ml-2 text-foreground-secondary underline"
                        :disabled="item.cancelling"
                        @click="cancel(item)"
                        >Descartar</button
                    >
                </template>
            </li>
        </ul>
    </div>
</template>
