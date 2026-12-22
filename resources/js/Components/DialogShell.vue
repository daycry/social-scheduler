<script setup>
import { computed, ref } from 'vue';
import BaseDialog from './BaseDialog.vue';

const props = defineProps({
    open: Boolean,
    title: { type: String, required: true },
    eyebrow: { type: String, default: '' },
    size: { type: /** @type {import('vue').PropType<keyof typeof widths>} */ (String), default: 'md' },
    // Panel lateral a toda altura en vez de ventana centrada.
    side: Boolean,
    closeable: { type: Boolean, default: true },
    // Se oculta cuando el contenido ya ofrece «Cancelar»; las confirmaciones (alertdialog) nunca lo muestran.
    closeButton: { type: Boolean, default: true },
    closeLabel: { type: String, default: '' },
    // Al abrir, el foco va al título: para diálogos que se leen antes de actuar.
    focusTitle: Boolean,
});
const emit = defineEmits(['close']);
const heading = ref(/** @type {HTMLElement | null} */ (null));
defineExpose({ focusTitle: () => heading.value?.focus() });

const widths = { sm: 'max-w-md', md: 'max-w-lg', lg: 'max-w-3xl', xl: 'max-w-4xl', full: 'max-w-7xl' };
const frame = computed(() =>
    props.side
        ? 'm-0 ml-auto h-dvh max-h-dvh w-full max-w-full sm:max-w-lg'
        : `m-auto w-[calc(100vw_-_2rem)] rounded-xl ${widths[props.size]}`,
);
</script>

<template>
    <BaseDialog
        :open="open"
        :closeable="closeable"
        :aria-label="title"
        class="overflow-hidden border-0 p-0 shadow-2xl"
        :class="frame"
        @close="emit('close')"
    >
        <div class="flex flex-col" :class="side ? 'h-full' : 'max-h-[calc(100dvh_-_3rem)]'">
            <header class="flex shrink-0 items-start justify-between gap-3 px-4 pb-3 pt-4 sm:px-6 sm:pt-6">
                <div class="min-w-0">
                    <p v-if="eyebrow" class="truncate text-sm font-medium text-foreground-muted">{{ eyebrow }}</p>
                    <h2
                        ref="heading"
                        class="break-words text-lg font-semibold text-foreground-strong"
                        :tabindex="focusTitle ? -1 : undefined"
                        :data-dialog-initial-focus="focusTitle || undefined"
                        >{{ title }}</h2
                    >
                </div>
                <button
                    v-if="closeButton && $attrs.role !== 'alertdialog'"
                    type="button"
                    class="btn-icon-close -my-1 shrink-0"
                    :disabled="!closeable"
                    :aria-label="closeLabel || `Cerrar ${title.toLowerCase()}`"
                    @click="emit('close')"
                    >×</button
                >
            </header>
            <div class="min-h-0 flex-1 overflow-y-auto px-4 pb-4 pt-1 sm:px-6 sm:pb-6"><slot /></div>
        </div>
    </BaseDialog>
</template>
