import { ref } from 'vue';

/**
 * Acción que una pantalla pide al servidor: `busy` mientras dura, `error` con el motivo del fallo y una sola a la vez.
 * Varias acciones de la misma pantalla pueden compartir `busy` o `error`.
 * @param {{ busy?: import('vue').Ref<boolean>, error?: import('vue').Ref<string> }} [state]
 */
export function useRequest({ busy = ref(false), error = ref('') } = {}) {
    /**
     * Devuelve si la acción ha terminado bien. `onFailure` recibe el fallo con su mensaje ya en `error`, por si la pantalla necesita otro.
     * @param {() => unknown} action
     * @param {(failure: any) => unknown} [onFailure]
     */
    async function run(action, onFailure) {
        if (busy.value) return false;
        busy.value = true;
        error.value = '';
        try {
            await action();
            return true;
        } catch (failure) {
            error.value = /** @type {Error} */ (failure).message;
            await onFailure?.(failure);
            return false;
        } finally {
            busy.value = false;
        }
    }

    return { busy, error, run };
}
