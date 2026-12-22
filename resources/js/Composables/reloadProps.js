import { router } from '@inertiajs/vue3';
import { silent } from './serverErrors.js';

/**
 * Recarga parcial para `usePolling`, sin que la pida nadie: sus fallos no interrumpen (`serverErrors.js`). Termina con la visita y se cancela con la señal (pestaña oculta o componente desmontado).
 * @param {string[]} only
 * @returns {import('./usePolling').PollingRequest}
 */
export const reloadProps = (only) => (signal) =>
    new Promise((resolve) => {
        /** @type {(() => void) | undefined} */
        let cancel;
        const abort = () => cancel?.();
        signal.addEventListener('abort', abort, { once: true });
        router.reload(
            silent({
                only,
                /** @param {{ cancel: () => void }} token */
                onCancelToken: (token) => {
                    cancel = token.cancel;
                    if (signal.aborted) abort();
                },
                onFinish: () => {
                    signal.removeEventListener('abort', abort);
                    resolve(undefined);
                },
            }),
        );
    });
