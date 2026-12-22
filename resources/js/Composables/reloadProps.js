import { router } from '@inertiajs/vue3';

/**
 * Recarga parcial para `usePolling`: termina con la visita y se cancela con la señal (pestaña oculta o componente desmontado).
 * @param {string[]} only
 * @returns {import('./usePolling').PollingRequest}
 */
export const reloadProps = (only) => (signal) => new Promise((resolve) => {
    /** @type {(() => void) | undefined} */
    let cancel;
    const abort = () => cancel?.();
    signal.addEventListener('abort', abort, { once: true });
    router.reload({
        only,
        onCancelToken: (token) => {
            cancel = token.cancel;
            if (signal.aborted) abort();
        },
        onFinish: () => {
            signal.removeEventListener('abort', abort);
            resolve(undefined);
        },
    });
});
