import { toValue } from 'vue';
import { router } from '@inertiajs/vue3';
import { usePolling } from '../../Composables/usePolling.js';

function reloadDesigns(signal) {
    return new Promise((resolve) => {
        let cancel;
        const abort = () => cancel?.();
        signal.addEventListener('abort', abort, { once: true });
        router.reload({
            only: ['designs'],
            onCancelToken: (token) => {
                cancel = token.cancel;
                if (signal.aborted) abort();
            },
            onFinish: () => {
                signal.removeEventListener('abort', abort);
                resolve();
            },
        });
    });
}

/** Las miniaturas se generan en segundo plano; mientras falte alguna se recarga el listado unas pocas veces. */
export function useThumbnailPolling(designs) {
    usePolling(() => toValue(designs).some((design) => design.thumbnail_status === 'pending'), reloadDesigns, {
        initialDelay: 8000,
        maxDelay: 16000,
        maxAttempts: 4,
    });
}
