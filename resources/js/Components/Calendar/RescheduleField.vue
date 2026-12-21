<script setup>
import { ref, watch } from 'vue';

/**
 * Fecha editable de la lista. Al teclear, el campo emite un cambio por cada parte (día, mes, hora): se aplica al salir o con Intro,
 * para no reprogramar a fechas intermedias. `apply` recibe el valor y una función que devuelve el campo a la fecha guardada.
 */
const props = defineProps({
    value: { type: String, required: true },
    label: { type: String, required: true },
});
const emit = defineEmits({
    /** @param {string} value @param {() => void} restore */
    apply: (value, restore) => typeof value === 'string' && typeof restore === 'function',
});

const draft = ref(props.value);
const restore = () => {
    draft.value = props.value;
};
watch(() => props.value, restore);

const apply = () => {
    if (!draft.value) return restore();
    if (draft.value !== props.value) emit('apply', draft.value, restore);
};
/** @param {KeyboardEvent} event */
const leave = (event) => {
    if (event.currentTarget instanceof HTMLElement) event.currentTarget.blur();
};
</script>

<template>
    <input
        v-model="draft"
        type="datetime-local"
        class="field w-auto py-1 text-xs"
        :aria-label="label"
        @blur="apply"
        @keydown.enter.prevent="leave"
    />
</template>
