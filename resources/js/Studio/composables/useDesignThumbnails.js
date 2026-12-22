import { toValue } from 'vue';
import { reloadProps } from '../../Composables/reloadProps.js';
import { usePolling } from '../../Composables/usePolling.js';

/** Las miniaturas se generan en segundo plano; mientras falte alguna se recarga el listado unas pocas veces. */
export function useDesignThumbnails(designs) {
    usePolling(
        () => toValue(designs).some((design) => design.thumbnail_status === 'pending'),
        reloadProps(['designs']),
        {
            initialDelay: 8000,
            maxDelay: 16000,
            maxAttempts: 4,
        },
    );
}
