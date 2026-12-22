import { computed, onBeforeUnmount, ref } from 'vue';
import { requestJson } from '../lib/http.js';
import { usePolling } from './usePolling.js';
import { useRequest } from './useRequest.js';

// Sin un solo byte y sin que el worker haya empezado ninguna pasada (`runs`, el latido) pasados estos minutos, lo más probable es que
// ningún worker esté atendiendo la cola `media`. La cola puede estar solo llena: tras el aviso se sigue comprobando.
const STALL_MS = 3 * 60 * 1000;
// Errores de consulta seguidos que se toleran antes de dar la importación por perdida (un fallo suelto de red no la mata).
const MAX_POLL_FAILURES = 3;

const call = (target, method, body) =>
    requestJson(method, target, {
        json: body,
        errorMessage: (data) =>
            data?.message || data?.errors?.url?.[0] || data?.errors?.file_id?.[0] || 'No se pudo importar el fichero.',
    });
const active = (item) => item.status === 'pendiente';

/**
 * Importaciones desde URL, Google Drive y GIF, que descarga el servidor: las pide, sigue su progreso y las cancela.
 * `onReady` recibe el archivo listo; `destination` da la marca y la carpeta de Recursos donde guardarlo.
 */
export function useMediaImports({ onReady, destination = () => ({}) }) {
    const { busy: sending, error, run } = useRequest();
    const items = ref([]); // { id, name, bytes, total, status, error, folder_id, stalled, cancelling, startedAt, failures }
    let alive = true;

    const tracked = (id) => items.value.some((item) => item.id === id);
    // Una recarga pedida antes de quitarla aún puede traerla.
    const dropped = new Set();
    const drop = (id) => {
        dropped.add(id);
        items.value = items.value.filter((item) => item.id !== id);
    };

    async function poll() {
        let progressed = false;
        for (const item of items.value.filter(active)) {
            try {
                const { asset } = await call(route('media.show', item.id), 'GET');
                // Cancelada o desmontada la página mientras se consultaba.
                if (!alive || !tracked(item.id)) continue;

                const bytes = asset.bytes ?? 0;
                const started = bytes > 0 || (asset.runs ?? 0) > 0;
                progressed ||= bytes !== item.bytes;
                Object.assign(item, {
                    name: asset.name,
                    bytes,
                    total: asset.total,
                    status: asset.status,
                    error: asset.error,
                    failures: 0,
                });
                // Si el worker acaba empezando (o trae bytes), el aviso de atasco se retira.
                if (started) item.stalled = false;

                if (asset.status === 'listo') {
                    drop(item.id);
                    onReady(asset, item);
                } else if (asset.status === 'pendiente' && !started && Date.now() - item.startedAt >= STALL_MS) {
                    item.stalled = true;
                }
            } catch (e) {
                if (!alive || !tracked(item.id)) continue;
                item.failures++;
                // Un 403/404 es definitivo (la poda la borró); un fallo suelto de red o un 5xx se reintenta en el siguiente sondeo.
                if (e.status === 403 || e.status === 404 || item.failures >= MAX_POLL_FAILURES) {
                    Object.assign(item, {
                        status: 'invalido',
                        error: 'No se pudo consultar el estado de la importación.',
                    });
                }
            }
        }
        // Con progreso se vuelve al intervalo corto; sin él, la espera se alarga hasta el máximo.
        if (progressed) polling.restart();
    }
    const polling = usePolling(() => items.value.some(active), poll, {
        initialDelay: 2000,
        maxDelay: 15000,
        maxAttempts: Infinity,
    });

    /** Añade a la lista las importaciones en curso o fallidas que ya conoce el servidor. */
    function track(assets) {
        for (const asset of assets) {
            if (tracked(asset.id) || dropped.has(asset.id)) continue;
            items.value.push({
                id: asset.id,
                name: asset.name,
                bytes: asset.bytes ?? 0,
                total: asset.total ?? null,
                status: asset.status,
                error: asset.error,
                folder_id: asset.folder_id ?? null,
                startedAt: Date.parse(asset.created_at) || Date.now(),
                stalled: false,
                cancelling: false,
                failures: 0,
            });
        }
        polling.restart();
    }

    /** Pide una importación; devuelve si el servidor la ha aceptado. */
    async function start(target, source) {
        return run(async () => {
            const place = destination();
            const { asset } = await call(target, 'POST', { ...source, ...place });
            track([{ ...asset, folder_id: place.folder_id }]);
        });
    }

    /** Cancela o descarta una importación: borra el archivo, así el worker la abandona y se libera su cupo de las 3 vivas. */
    async function cancel(item) {
        if (item.cancelling) return;
        item.cancelling = true;
        error.value = '';
        try {
            await call(route('media.destroy', item.id), 'DELETE');
            drop(item.id);
        } catch (e) {
            if (e.status === 404) return drop(item.id);
            item.cancelling = false;
            error.value = e.message || 'No se pudo cancelar la importación.';
        }
    }

    onBeforeUnmount(() => {
        alive = false;
    });

    return {
        sending,
        error,
        items,
        start,
        track,
        cancel,
        // Una importación atascada no cuenta: no se sabe cuándo terminará.
        busy: computed(() => sending.value || items.value.some((item) => active(item) && !item.stalled)),
    };
}
