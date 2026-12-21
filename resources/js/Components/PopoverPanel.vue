<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * Panel desplegable no modal que cuelga de un botón (`trigger`). Al abrirse recibe el foco, el tabulador da la vuelta dentro,
 * y Escape o un clic fuera lo cierran (`@close`). Al cerrarse, el foco vuelve al botón si estaba dentro del panel.
 * Quien lo usa pone la posición y el ancho con `class`, y puede marcar el foco inicial con `data-popover-initial-focus`.
 */
defineOptions({ inheritAttrs: false });
const props = defineProps({
    open: Boolean,
    label: { type: String, required: true },
    trigger: { type: /** @type {import('vue').PropType<HTMLElement | null>} */ (Object), default: null },
});
const emit = defineEmits(['close']);
const panel = ref(/** @type {HTMLElement | null} */ (null));

/** @returns {HTMLElement[]} Controles que alcanza el tabulador. */
const focusable = () =>
    [...(panel.value?.querySelectorAll('a[href], button, input, select, textarea, [tabindex]') ?? [])].filter(
        /** @returns {element is HTMLElement} */
        (element) => element instanceof HTMLElement && element.tabIndex >= 0 && !element.matches(':disabled'),
    );

/** @param {KeyboardEvent} event */
function wrapFocus(event) {
    const items = focusable();
    if (!items.length) return;
    const edge = event.shiftKey ? items[0] : items[items.length - 1];
    if (document.activeElement !== edge) return;
    event.preventDefault();
    (event.shiftKey ? items[items.length - 1] : items[0]).focus();
}

/** @param {PointerEvent} event */
function closeOnOutside(event) {
    if (!props.open || !(event.target instanceof Element) || !panel.value) return;
    if (panel.value.contains(event.target) || props.trigger?.contains(event.target)) return;
    // Un diálogo modal abierto desde el panel (una confirmación) está encima, no fuera.
    const modal = event.target.closest('dialog[open]');
    if (modal && !modal.contains(panel.value)) return;
    emit('close');
}

watch(
    () => props.open,
    async (open) => {
        const returnFocus = !open && panel.value?.contains(document.activeElement);
        await nextTick();
        if (returnFocus) props.trigger?.focus();
        if (!open || !panel.value) return;
        const initial = panel.value.querySelector('[data-popover-initial-focus]');
        (initial instanceof HTMLElement ? initial : focusable()[0])?.focus();
    },
    { immediate: true },
);
onMounted(() => document.addEventListener('pointerdown', closeOnOutside, true));
onBeforeUnmount(() => document.removeEventListener('pointerdown', closeOnOutside, true));
</script>

<template>
    <div
        v-if="open"
        ref="panel"
        role="dialog"
        :aria-label="label"
        class="absolute z-30 mt-1 rounded-lg border border-border bg-surface p-3 shadow-lg"
        v-bind="$attrs"
        @keydown.esc.prevent.stop="emit('close')"
        @keydown.tab="wrapFocus"
    >
        <slot />
    </div>
</template>
