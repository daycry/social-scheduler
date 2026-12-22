<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';

const props = defineProps({
    align: {
        type: /** @type {import('vue').PropType<'left' | 'right' | 'center'>} */ (String),
        default: 'right',
    },
    width: {
        type: /** @type {import('vue').PropType<'48' | '64' | '72'>} */ (String),
        default: '48',
    },
    contentClasses: {
        type: String,
        default: 'py-1 bg-surface-raised',
    },
});

const root = ref(/** @type {HTMLElement | null} */ (null));
const trigger = ref(/** @type {HTMLElement | null} */ (null));
const open = ref(false);

/** @param {boolean} restoreFocus */
function close(restoreFocus = false) {
    open.value = false;
    if (restoreFocus) {
        const target = trigger.value?.querySelector('button, a[href], [tabindex]');
        if (target instanceof HTMLElement) target.focus({ preventScroll: true });
    }
}

/** Devuelve el foco al botón antes de que actúe la opción: si abre un diálogo, al cerrarlo se vuelve a ese botón y no a una opción oculta. */
function closeOnChoice() {
    close(true);
}

/** @param {Event} event */
function isOutside(event) {
    return open.value && root.value !== null && !event.composedPath().includes(root.value);
}

/** @param {PointerEvent} event */
function stopOutsidePointer(event) {
    if (!isOutside(event)) return;

    // El primer clic exterior solo cierra el menú. No cambia el foco ni activa otro control.
    event.preventDefault();
    event.stopPropagation();
}

/** @param {MouseEvent} event */
function closeOnOutsideClick(event) {
    if (!isOutside(event)) return;

    if (event.detail > 0 || (event.type === 'auxclick' && event.button === 1)) {
        event.preventDefault();
        event.stopPropagation();
        close(true);
    } else {
        close();
    }
}

/** @param {KeyboardEvent} event */
function closeOnEscape(event) {
    if (!open.value || event.defaultPrevented || event.key !== 'Escape') return;
    event.preventDefault();
    close(true);
}

/** @param {FocusEvent} event */
function closeOnFocusOut(event) {
    if (open.value && event.relatedTarget instanceof Node && !root.value?.contains(event.relatedTarget)) {
        close();
    }
}

/** @type {Document | undefined} */
let ownerDocument;
onMounted(() => {
    ownerDocument = root.value?.ownerDocument;
    ownerDocument?.addEventListener('pointerdown', stopOutsidePointer, true);
    ownerDocument?.addEventListener('click', closeOnOutsideClick, true);
    ownerDocument?.addEventListener('auxclick', closeOnOutsideClick, true);
    ownerDocument?.addEventListener('keydown', closeOnEscape);
});
onUnmounted(() => {
    ownerDocument?.removeEventListener('pointerdown', stopOutsidePointer, true);
    ownerDocument?.removeEventListener('click', closeOnOutsideClick, true);
    ownerDocument?.removeEventListener('auxclick', closeOnOutsideClick, true);
    ownerDocument?.removeEventListener('keydown', closeOnEscape);
});

const widthClass = computed(() => {
    return {
        48: 'w-48',
        64: 'w-64',
        72: 'w-72',
    }[props.width];
});

const alignmentClasses = computed(() => {
    if (props.align === 'left') {
        return 'ltr:origin-top-left rtl:origin-top-right inset-s-0';
    } else if (props.align === 'right') {
        return 'ltr:origin-top-right rtl:origin-top-left inset-e-0';
    } else {
        return 'origin-top';
    }
});
</script>

<template>
    <div ref="root" class="relative" @focusout="closeOnFocusOut">
        <div ref="trigger" @click="open = !open">
            <slot name="trigger" :open="open" />
        </div>

        <Transition
            enter-active-class="transition ease-out duration-200"
            enter-from-class="opacity-0 scale-95"
            enter-to-class="opacity-100 scale-100"
            leave-active-class="transition ease-in duration-75"
            leave-from-class="opacity-100 scale-100"
            leave-to-class="opacity-0 scale-95"
        >
            <div
                v-show="open"
                class="absolute z-50 mt-2 rounded-lg shadow-lg"
                :class="[widthClass, alignmentClasses]"
                style="display: none"
                :inert="!open || undefined"
                @click.capture="closeOnChoice"
            >
                <div class="rounded-lg ring-1 ring-border" :class="contentClasses">
                    <slot name="content" />
                </div>
            </div>
        </Transition>
    </div>
</template>
