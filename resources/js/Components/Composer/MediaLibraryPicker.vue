<script setup>
import { ref } from 'vue';
import { useConfirm } from '@/Composables/useConfirm';
import BaseDialog from '@/Components/BaseDialog.vue';
import ResourceBrowser from '@/Pages/Resources/ResourceBrowser.vue';

defineProps({
    brandId: String,
    scope: { type: String, default: 'picker' },
    kind: String,
    selectedIds: Array,
    returnFocusTo: Object,
    filterAsset: Function,
    multiple: Boolean,
    emptyMessage: { type: String, default: 'Esta carpeta no contiene imágenes ni vídeos.' },
});
const emit = defineEmits(['select', 'close']);
const browser = ref(null);
const ask = useConfirm();
async function finish(event, choice) {
    if (browser.value?.uploading && !await ask({
        title: 'Hay subidas en curso',
        message: 'Todavía se están subiendo archivos. ¿Quieres cerrar el selector?',
        confirmLabel: 'Cerrar selector',
        cancelLabel: 'Seguir aquí',
    })) return;
    if (event === 'select') emit('select', choice);
    else emit('close');
}
</script>

<template>
    <BaseDialog
        open
        :return-focus-to="returnFocusTo"
        aria-labelledby="media-library-title"
        class="m-auto w-[calc(100vw_-_2rem)] max-w-4xl rounded-lg border-0 bg-surface p-5 shadow-xl backdrop:bg-overlay-strong/50"
        @close="finish('close')"
    >
        <header class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h2 id="media-library-title" class="text-lg font-semibold text-foreground-strong">Elegir de Recursos</h2>
            <button type="button" class="btn-secondary" @click="finish('close')">Cerrar Recursos</button>
        </header>
        <ResourceBrowser
            ref="browser"
            :key="brandId"
            :brand-id="brandId"
            :scope="scope"
            initial-focus
            :kind="kind"
            :selected-ids="selectedIds"
            :multiple="multiple"
            :filter-asset="filterAsset"
            :empty-message="emptyMessage"
            @select="finish('select', $event)"
        />
    </BaseDialog>
</template>
