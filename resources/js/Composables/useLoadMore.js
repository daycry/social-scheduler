import { onBeforeUnmount, ref, watch } from 'vue';

/**
 * Pide la página siguiente cuando el elemento devuelto entra en pantalla.
 * @param {() => Promise<boolean | undefined>} more resuelve `true` si ha cargado una página
 */
export function useLoadMore(more) {
    const sentinel = ref(/** @type {HTMLElement | null} */ (null));
    /** @type {IntersectionObserver | undefined} */
    let observer;
    watch(
        sentinel,
        (element) => {
            observer?.disconnect();
            if (!element) return;
            observer = new IntersectionObserver(async (entries) => {
                if (!entries.some((entry) => entry.isIntersecting) || !(await more()) || sentinel.value !== element)
                    return;
                // Si la página nueva no llena la pantalla, el elemento sigue visible y hay que volver a comprobarlo.
                observer?.unobserve(element);
                observer?.observe(element);
            });
            observer.observe(element);
        },
        { flush: 'post' },
    );
    onBeforeUnmount(() => observer?.disconnect());

    return sentinel;
}
