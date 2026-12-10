<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { templatePreview } from '@/Studio/previews';
const props = defineProps({ templateKey: { type: String, required: true }, pageIndex: { type: Number, default: 0 }, kit: { type: Object, default: () => ({}) }, fonts: { type: Array, default: () => [] } });
const container = ref(null), url = ref(''), failed = ref(false);
let observer, visible = false, generation = 0;
const load = async () => {
    if (!visible) return;
    const token = ++generation;
    failed.value = false;
    if (url.value) URL.revokeObjectURL(url.value);
    url.value = '';
    try {
        const blob = await templatePreview(props.templateKey, props.kit, props.fonts, props.pageIndex);
        if (token !== generation) return;
        url.value = URL.createObjectURL(blob);
    } catch { if (token === generation) failed.value = true; }
};
onMounted(() => {
    observer = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) { visible = true; observer.disconnect(); load(); }
    }, { rootMargin: '160px' });
    observer.observe(container.value);
});
watch(() => [props.pageIndex, props.templateKey, JSON.stringify(props.kit), props.fonts.map(font => `${font.id}:${font.sha256}`).join(',')], load);
onBeforeUnmount(() => { generation++; observer?.disconnect(); if (url.value) URL.revokeObjectURL(url.value); });
</script>

<template>
    <div
        ref="container"
        class="flex aspect-[4/3] items-center justify-center overflow-hidden rounded-xl bg-surface-hover p-3"
        aria-hidden="true"
    >
        <img v-if="url" :src="url" alt="" class="max-h-full max-w-full object-contain shadow-sm" />
        <span
            v-else
            class="text-center text-xs text-foreground-subtle"
            >{{ failed ? 'Vista previa no disponible' : 'Preparando vista previa…' }}</span
        >
    </div>
</template>
