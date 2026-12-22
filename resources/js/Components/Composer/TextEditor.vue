<script setup>
import { ref } from 'vue';
import { useInsertableField } from '@/Composables/composer/useInsertableField';

/**
 * Área de texto grande del compositor. Expone `insertAtCursor(texto)` (`useInsertableField`).
 */
const props = defineProps({
    modelValue: { type: String, default: '' },
    disabled: { type: Boolean, default: false },
    // `id` del textarea (el texto común es `text`; el de una red, `text-target-<cuenta>`) y etiqueta accesible cuando no hay un <label>.
    id: { type: String, default: 'text' },
    label: { type: String, default: null },
});
const emit = defineEmits(['update:modelValue']);

const area = ref(null);

const { insertAtCursor, activate } = useInsertableField(area, (text) => emit('update:modelValue', text));

defineExpose({ insertAtCursor, focus: () => area.value?.focus() });
</script>

<template>
    <textarea
        :id="id"
        :aria-label="label"
        ref="area"
        :value="modelValue"
        :disabled="disabled"
        rows="9"
        class="field mt-1 min-h-[12rem] resize-y text-base"
        @focus="activate"
        @input="emit('update:modelValue', $event.target.value)"
    ></textarea>
</template>
