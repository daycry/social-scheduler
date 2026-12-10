<script setup>
import { ref } from 'vue';
import TemplatePreview from './TemplatePreview.vue';

defineProps({
    template: { type: Object, required: true },
    kit: { type: Object, required: true },
    fonts: { type: Array, required: true },
    disabled: Boolean,
});
defineEmits(['create']);
const pageIndex = ref(0);
</script>

<template>
    <div class="min-w-0">
        <button
            type="button"
            class="block w-full break-words rounded-xl text-left transition hover:-translate-y-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
            :disabled="disabled"
            @click="$emit('create')"
        >
            <TemplatePreview :template-key="template.key" :kit="kit" :fonts="fonts" :page-index="pageIndex" />
            <span class="mt-2 block text-sm font-semibold">{{ template.name }}</span>
            <span class="mt-1 block text-xs text-foreground-subtle">
                {{ template.category }} · {{ template.width }} ×
                {{ template.height
                }}<span v-if="template.motion"> · Animada</span>
            </span>
        </button>
        <div
            v-if="template.pages > 1"
            role="group"
            :aria-label="'Páginas de ' + template.name"
            class="mt-1 flex items-center justify-between gap-1"
        >
            <button
                type="button"
                aria-label="Página anterior"
                :disabled="pageIndex === 0"
                class="size-11 rounded-lg text-xl hover:bg-surface-hover disabled:opacity-30"
                @click="pageIndex--"
                >‹</button
            >
            <span aria-live="polite" aria-atomic="true" class="text-xs tabular-nums"
                ><span class="sr-only">Página </span>{{ pageIndex + 1 }} de {{ template.pages }}</span
            >
            <button
                type="button"
                aria-label="Página siguiente"
                :disabled="pageIndex + 1 === template.pages"
                class="size-11 rounded-lg text-xl hover:bg-surface-hover disabled:opacity-30"
                @click="pageIndex++"
                >›</button
            >
        </div>
    </div>
</template>
