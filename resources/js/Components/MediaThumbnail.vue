<script setup>
import { computed, ref } from 'vue';
import Icon from '@/Components/Icon.vue';
import { formatDuration, kindIcons, kindLabels } from '@/lib/media';

const props = defineProps({
    asset: Object,
    resource: Boolean,
    square: Boolean,
    /** Solo escribe debajo cuando falta la vista previa. */
    plain: Boolean,
});
const failedUrl = ref(null);
const url = computed(() => (props.resource ? props.asset?.resource_thumbnail_url : props.asset?.thumbnail_url));
const available = computed(() => url.value && failedUrl.value !== url.value);
const visual = computed(() => ['image', 'video'].includes(props.asset?.kind));
const label = computed(() => {
    const { kind, duration, thumbnail_pending: pending } = props.asset ?? {};
    if (pending) return 'Generando vista previa…';
    if (kind === 'image' && !available.value) return 'Imagen no disponible';
    const name = kindLabels[kind] ?? 'Archivo';
    return duration == null ? name : name + ' · ' + formatDuration(duration);
});
</script>

<template>
    <span class="block min-w-0">
        <span
            class="flex w-full items-center justify-center overflow-hidden rounded-sm bg-surface-hover text-foreground-subtle"
            :class="square ? 'aspect-square' : 'aspect-video'"
        >
            <img
                v-if="available"
                :src="url"
                alt=""
                loading="lazy"
                draggable="false"
                class="h-full w-full object-contain"
                @error="failedUrl = url"
            />
            <Icon v-else :name="kindIcons[asset?.kind] ?? 'doc'" class="h-8 w-8 max-w-[50%]" />
        </span>
        <span v-if="!plain || (visual && !available)" class="block text-xs text-foreground-secondary">{{ label }}</span>
    </span>
</template>
