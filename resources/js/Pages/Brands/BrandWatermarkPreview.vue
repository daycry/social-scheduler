<script setup>
import { computed, ref } from 'vue';
import { watermarkBox } from '@/Studio/watermark';

const props = defineProps({ asset: { type: Object, required: true }, settings: { type: Object, required: true } });
const dimensions = ref(null);
const failed = ref(false);
const canvasSize = 1080;
const style = computed(() => {
    if (!dimensions.value) return { visibility: 'hidden' };
    const { width, height } = dimensions.value;
    const box = watermarkBox(canvasSize, canvasSize, width, height, props.settings);
    const percent = pixels => (100 * pixels / canvasSize) + '%';
    return { left: percent(box.x), top: percent(box.y), width: percent(box.width), height: percent(box.height), opacity: box.opacity };
});
</script>

<template>
    <figure class="space-y-2">
        <figcaption class="text-sm font-medium">Vista previa de la marca de agua · Publicación cuadrada</figcaption>
        <div
            class="relative aspect-square w-full max-w-xs overflow-hidden rounded-lg bg-gradient-to-br from-slate-200 via-slate-400 to-slate-700"
        >
            <img
                :src="asset.preview_url"
                :alt="'Vista previa de ' + asset.name"
                class="absolute [image-orientation:none]"
                :style="style"
                @load="dimensions = { width: asset.width || $event.target.naturalWidth, height: asset.height || $event.target.naturalHeight }"
                @error="failed = true"
            />
        </div>
        <p v-if="failed" role="alert" class="text-sm text-danger">No se pudo cargar la vista previa.</p>
        <p v-else-if="!dimensions" role="status" class="text-sm text-foreground-muted">Cargando vista previa…</p>
    </figure>
</template>
