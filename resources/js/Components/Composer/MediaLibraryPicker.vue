<script setup>
import { ref } from 'vue';
import { useConfirm } from '@/Composables/useConfirm';
import DialogShell from '@/Components/DialogShell.vue';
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
    <DialogShell
        open
        :return-focus-to="returnFocusTo"
        title="Elegir de Recursos"
        close-label="Cerrar Recursos"
        size="xl"
        @close="finish('close')"
    >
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
    </DialogShell>
</template>
