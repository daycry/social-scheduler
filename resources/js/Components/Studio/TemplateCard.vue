<script setup>
import { computed, ref } from 'vue';
import Icon from '@/Components/Icon.vue';
import TemplatePreview from './TemplatePreview.vue';

const props = defineProps({
    design: { type: Object, required: true },
    kit: { type: Object, required: true },
    fonts: { type: Array, required: true },
    disabled: Boolean,
});
defineEmits(['create']);

const template = ref(props.design.variants[0]);
const pageIndex = ref(0);
const details = computed(() =>
    [
        `${template.value.width} × ${template.value.height}`,
        template.value.pages > 1 && `${template.value.pages} páginas`,
        template.value.motion && 'Animada',
    ]
        .filter(Boolean)
        .join(' · '),
);

function choose(variant) {
    template.value = variant;
    pageIndex.value = 0;
}
</script>

<template>
    <article class="card flex min-w-0 flex-col overflow-hidden" data-testid="template-card">
        <!-- La miniatura repite la acción del botón para el ratón; el teclado y el lector usan el botón. -->
        <div
            class="relative"
            :class="disabled ? '' : 'cursor-pointer'"
            data-testid="template-preview"
            @click="disabled || $emit('create', template)"
        >
            <TemplatePreview :template-key="template.key" :kit="kit" :fonts="fonts" :page-index="pageIndex" />
        </div>
        <div
            v-if="template.pages > 1"
            role="group"
            :aria-label="`Páginas de ${template.name}`"
            class="flex items-center justify-between gap-1 border-t border-border-subtle px-2"
        >
            <button
                type="button"
                aria-label="Página anterior"
                :disabled="pageIndex === 0"
                class="flex size-11 items-center justify-center rounded-lg hover:bg-surface-hover disabled:opacity-30"
                @click="pageIndex--"
            >
                <Icon name="chevronLeft" class="h-5 w-5" />
            </button>
            <span aria-live="polite" aria-atomic="true" class="text-xs tabular-nums"
                ><span class="sr-only">Página </span>{{ pageIndex + 1 }} de {{ template.pages }}</span
            >
            <button
                type="button"
                aria-label="Página siguiente"
                :disabled="pageIndex === template.pages - 1"
                class="flex size-11 items-center justify-center rounded-lg hover:bg-surface-hover disabled:opacity-30"
                @click="pageIndex++"
            >
                <Icon name="chevronRight" class="h-5 w-5" />
            </button>
        </div>
        <div class="flex flex-1 flex-col gap-3 border-t border-border-subtle p-4">
            <div>
                <h3 class="font-semibold text-foreground-strong">{{ design.name }}</h3>
                <p class="mt-1 text-sm text-foreground-muted">{{ design.description }}</p>
            </div>
            <div
                v-if="design.variants.length > 1"
                role="group"
                :aria-label="`Formato de ${design.name}`"
                class="flex flex-wrap gap-1.5"
            >
                <button
                    v-for="variant in design.variants"
                    :key="variant.key"
                    type="button"
                    class="chip"
                    :aria-pressed="variant.key === template.key"
                    @click="choose(variant)"
                    >{{ variant.label }}</button
                >
            </div>
            <div class="mt-auto flex flex-wrap items-center justify-between gap-2">
                <span class="text-xs text-foreground-subtle">{{ details }}</span>
                <button
                    type="button"
                    class="btn-primary"
                    :aria-label="`Usar plantilla ${template.name}`"
                    :disabled="disabled"
                    @click="$emit('create', template)"
                    >Usar plantilla</button
                >
            </div>
        </div>
    </article>
</template>
