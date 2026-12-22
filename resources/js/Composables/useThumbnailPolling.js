import { watch } from 'vue';
import { usePolling } from './usePolling.js';

/**
 * Consulta las vistas previas que se están generando mientras quede alguna; una nueva reinicia los intentos.
 * @param {import('vue').Ref<{ id: string, thumbnail_pending?: boolean }[]>} assets
 * @param {(signal: AbortSignal) => Promise<unknown>} update
 */
export function useThumbnailPolling(assets, update) {
    const pending = () => assets.value.filter((asset) => asset.thumbnail_pending).map((asset) => asset.id);
    const { restart } = usePolling(() => pending().length > 0, update, {
        initialDelay: 4000,
        maxDelay: 30000,
        maxAttempts: 10,
    });
    watch(pending, (ids, before) => {
        if (ids.some((id) => !before.includes(id))) restart();
    });
}
