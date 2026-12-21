<script setup>
import { ref } from 'vue';
import { useDeferredDialog } from '@/Composables/useDeferredDialog';

/** Botón que abre el selector de Recursos de la marca y emite lo elegido: un archivo o, con `multiple`, varios en orden. */
defineOptions({ inheritAttrs: false });
defineProps({
    brandId: { type: String, required: true },
    kind: String,
    selectedIds: { type: Array, default: () => [] },
    multiple: Boolean,
});
const emit = defineEmits(['select']);
const opener = ref(null);
const picker = useDeferredDialog(() => import('@/Components/Composer/MediaLibraryPicker.vue'));

function select(choice) {
    picker.close();
    emit('select', choice);
}
defineExpose({ focus: () => opener.value?.focus() });
</script>

<template>
    <button
        ref="opener"
        type="button"
        class="btn btn-secondary"
        v-bind="$attrs"
        @pointerenter="picker.prepare"
        @focus="picker.prepare"
        @click="picker.show"
        ><slot>Elegir de Recursos</slot></button
    >
    <component
        :is="picker.component"
        v-if="picker.open"
        :brand-id="brandId"
        :kind="kind"
        :selected-ids="selectedIds"
        :multiple="multiple"
        :return-focus-to="opener"
        :empty-message="kind === 'image' ? 'Esta carpeta no contiene imágenes.' : undefined"
        @select="select"
        @close="picker.close"
    />
</template>
