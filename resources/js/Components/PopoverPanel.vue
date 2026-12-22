<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * Panel desplegable no modal que cuelga de un botón (`trigger`). Al abrirse recibe el foco, el tabulador da la vuelta dentro,
 * y Escape o un clic fuera lo cierran (`@close`). Al cerrarse, el foco vuelve al botón si estaba dentro del panel o se había perdido.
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

// Un diálogo modal abierto desde el panel (una confirmación) está encima, no fuera: sus clics y su Escape no cierran el panel.
/** @param {Element | null} dialog */
const isAbove = (dialog) => Boolean(dialog && !dialog.contains(panel.value));

/** @param {PointerEvent} event */
function closeOnOutside(event) {
    if (!props.open || !(event.target instanceof Element) || !panel.value) return;
    if (panel.value.contains(event.target) || props.trigger?.contains(event.target)) return;
    if (isAbove(event.target.closest('dialog[open]'))) return;
    emit('close');
}

/**
 * En el documento y no en el panel: el foco puede haberse perdido al desaparecer el control que lo tenía.
 * @param {KeyboardEvent} event
 */
function closeOnEscape(event) {
    if (event.key !== 'Escape' || !props.open || [...document.querySelectorAll('dialog[open]')].some(isAbove)) return;
    event.preventDefault();
    event.stopPropagation();
    emit('close');
}

watch(
    () => props.open,
    async (open) => {
        const returnFocus = !open && (document.activeElement === document.body || panel.value?.contains(document.activeElement));
        await nextTick();
        if (returnFocus) props.trigger?.focus();
        if (!open || !panel.value) return;
        const initial = panel.value.querySelector('[data-popover-initial-focus]');
        (initial instanceof HTMLElement ? initial : focusable()[0])?.focus();
    },
    { immediate: true },
);
onMounted(() => {
    document.addEventListener('pointerdown', closeOnOutside, true);
    document.addEventListener('keydown', closeOnEscape, true);
});
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', closeOnOutside, true);
    document.removeEventListener('keydown', closeOnEscape, true);
});
</script>

<template>
    <div
        v-if="open"
        ref="panel"
        role="dialog"
        :aria-label="label"
        class="absolute z-30 mt-1 rounded-lg border border-border bg-surface p-3 shadow-lg"
        v-bind="$attrs"
        @keydown.tab="wrapFocus"
    >
        <slot />
    </div>
</template>
