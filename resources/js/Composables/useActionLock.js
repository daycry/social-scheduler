import { nextTick, onScopeDispose, readonly, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { serverFailure } from './serverErrors.js';

/**
 * `true` mientras el servidor atiende una acción (cualquier visita que no sea de lectura). Inertia aborta la visita en curso al empezar
 * otra, aunque el servidor ya la haya aplicado: una página con varias acciones a la vista las deshabilita hasta que termina la que está
 * en marcha. Deshabilitar un control le quita el foco, así que al terminar vuelve a donde estaba; si la
 * acción ha fallado y hay un diálogo que lo explica, al cerrarlo.
 */
export function useActionLock() {
    const busy = ref(false);
    /** @type {Element | null} */
    let focused = null;
    const restoreFocus = () => {
        if (document.activeElement === document.body && focused instanceof HTMLElement)
            focused.focus({ preventScroll: true });
        focused = null;
    };
    watch(
        serverFailure,
        (failure) => {
            if (!failure) restoreFocus();
        },
        { flush: 'post' },
    );

    const stops = [
        router.on('start', ({ detail: { visit } }) => {
            if (visit.async || visit.method === 'get') return;
            focused = document.activeElement;
            busy.value = true;
        }),
        router.on('finish', async ({ detail: { visit } }) => {
            if (visit.async || visit.method === 'get') return;
            busy.value = false;
            await nextTick();
            if (!serverFailure.value) restoreFocus();
        }),
    ];
    onScopeDispose(() => stops.forEach((stop) => stop()));

    return readonly(busy);
}
