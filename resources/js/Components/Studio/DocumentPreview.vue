<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { documentPreview } from '@/Studio/previews';

/** Imagen de la primera página de un documento que todavía no está guardado. */
const props = defineProps({
    document: { type: Object, required: true },
    label: { type: String, required: true },
    assets: { type: Array, default: () => [] },
    fonts: { type: Array, default: () => [] },
    chartResources: { type: Object, default: null },
});
const url = ref('');
const failed = ref(false);
let generation = 0;

const clear = () => {
    if (url.value) URL.revokeObjectURL(url.value);
    url.value = '';
};
watch(
    () => props.document,
    async (document) => {
        const token = ++generation;
        failed.value = false;
        try {
            const blob = await documentPreview(document, props);
            if (token !== generation) return;
            clear();
            url.value = URL.createObjectURL(blob);
        } catch {
            if (token !== generation) return;
            clear();
            failed.value = true;
        }
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    generation++;
    clear();
});
</script>

<template>
    <div class="flex aspect-square items-center justify-center overflow-hidden rounded-xl bg-surface-hover p-3">
        <img
            v-if="url"
            :src="url"
            :alt="label"
            class="max-h-full max-w-full object-contain shadow-sm"
            data-testid="document-preview"
        />
        <span
            v-else
            class="text-center text-xs text-foreground-subtle"
            >{{ failed ? 'Vista previa no disponible' : 'Preparando vista previa…' }}</span
        >
    </div>
</template>
