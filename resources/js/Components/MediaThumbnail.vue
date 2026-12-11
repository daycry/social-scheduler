<script setup>
import { computed, ref } from 'vue';

const props = defineProps({ asset: Object, resource: Boolean });
const failedUrl = ref(null);
const url = computed(() => (props.resource ? props.asset?.resource_thumbnail_url : props.asset?.thumbnail_url));
const available = computed(() => url.value && failedUrl.value !== url.value);
const label = computed(() => {
    if (props.asset?.kind === 'video') {
        return props.asset.duration == null ? 'Vídeo' : `Vídeo · ${props.asset.duration} s`;
    }
    if (props.asset?.kind === 'image') return available.value ? 'Imagen' : 'Imagen no disponible';
    return 'Archivo';
});
</script>

<template>
    <span class="block min-w-0">
        <img
            v-if="available"
            :src="url"
            alt=""
            loading="lazy"
            class="aspect-video w-full rounded object-cover"
            @error="failedUrl = url"
        />
        <span class="block text-xs text-foreground-secondary">{{ label }}</span>
    </span>
</template>
