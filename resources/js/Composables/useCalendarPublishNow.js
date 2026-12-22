import { router } from '@inertiajs/vue3';
import { onMounted, ref, watch } from 'vue';
import { reloadProps } from './reloadProps.js';
import { usePolling } from './usePolling.js';

/** @import { CalendarItem, ScheduledCalendarItem, UndatedCalendarItem } from '@/types/calendar' */
/** @import { SessionFlash } from '@/types/shell' */

/**
 * @param {{
 *     getItems: () => ScheduledCalendarItem[],
 *     getUndated: () => UndatedCalendarItem[],
 *     getFlash: () => SessionFlash | undefined,
 * }} options
 */
export function useCalendarPublishNow({ getItems, getUndated, getFlash }) {
    // Confirmación -> POST posts/{id}/publish-now. La tarjeta muestra «Enviando…» mientras la petición va y, después, hasta que el
    // worker reclama el destino (el estado deja de ser borrador/programada): entre tanto se refresca el calendario cada pocos segundos.
    /** @type {import('vue').Ref<CalendarItem | null>} */
    const confirming = ref(null);
    /** @type {import('vue').Ref<HTMLElement | SVGElement | null>} */
    const opener = ref(null);
    /** @type {import('vue').Ref<Set<string>>} */
    const sending = ref(new Set());
    /** @param {CalendarItem} item @param {Event} [event] */
    const askPublishNow = (item, event) => {
        const target = event?.currentTarget;
        opener.value = target instanceof HTMLElement || target instanceof SVGElement ? target : null;
        confirming.value = item;
    };
    const PENDING = ['borrador', 'programada'];
    // Ids ya aceptados por el servidor que siguen «Enviando…»: mientras quede alguno se sondea.
    /** @type {import('vue').Ref<Set<string>>} */
    const accepted = ref(new Set());
    const { exhausted, restart } = usePolling(
        () => accepted.value.size > 0,
        reloadProps(['items', 'undated', 'flash']),
        { initialDelay: 4000, maxDelay: 4000, maxAttempts: 15 },
    );
    // Se agotaron las vueltas: la tarjeta deja de decir «Enviando…» aunque el estado no haya cambiado.
    watch(exhausted, (value) => {
        if (value) accepted.value.forEach(stopSending);
    });
    /** @param {string} id */
    const track = (id) => {
        sending.value = new Set(sending.value).add(id);
        accepted.value = new Set(accepted.value).add(id);
        restart();
    };
    /** @param {CalendarItem} item */
    const publishNow = (item) => {
        confirming.value = null;
        sending.value = new Set(sending.value).add(item.id);
        let resolved = false;
        router.post(
            route('posts.publish-now', item.id),
            {},
            {
                preserveScroll: true,
                onSuccess: () => {
                    resolved = true;
                    // Un rechazo (flash.error) solo libera la tarjeta que ha respondido: otra puede seguir publicándose.
                    if (getFlash()?.error) stopSending(item.id);
                    // Si la respuesta ya trae el estado nuevo, la tarjeta está liberada y no hay nada que sondear.
                    else if (sending.value.has(item.id)) track(item.id);
                },
                // Otra acción ha interrumpido la visita, pero el servidor puede haberla atendido: no se vuelve a ofrecer, se sondea su estado.
                onCancel: () => {
                    resolved = true;
                    track(item.id);
                },
                // También sin respuesta válida: un error 500 o un corte de red no pasan por `onError`.
                onFinish: () => {
                    if (!resolved) stopSending(item.id);
                },
            },
        );
    };
    /** @param {string} id */
    const stopSending = (id) => {
        for (const ids of [sending, accepted]) ids.value = new Set([...ids.value].filter((other) => other !== id));
    };
    // Un estado distinto de pendiente libera la tarjeta.
    watch(
        () => [getItems(), getUndated()],
        () => {
            const all = [...getItems(), ...getUndated()];
            for (const id of sending.value) {
                const item = all.find((i) => i.id === id);
                if (!item || !PENDING.includes(item.status)) stopSending(id);
            }
        },
    );
    // «Publicar ahora» desde el compositor redirige aquí con el id del post: se sondea igual que desde el calendario.
    onMounted(() => {
        const id = getFlash()?.publishing_post_id;
        if (id) track(id);
    });

    return { confirming, opener, sending, askPublishNow, publishNow };
}
