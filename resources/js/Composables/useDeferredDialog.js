import { onScopeDispose, shallowReactive } from 'vue';
import { serverFailure } from './serverErrors.js';

/**
 * Diálogo cuyo código se descarga al pedirlo. `open` pasa a `true` cuando el diálogo ya se puede pintar entero: no hay parpadeo y el
 * botón conserva el foco hasta que el diálogo lo toma. `prepare` adelanta la descarga al pasar por el botón. Se usa con
 * `<component :is="dialog.component" v-if="dialog.open" @close="dialog.close" />`.
 * @param {() => Promise<{ default: import('vue').Component }>} load
 */
export function useDeferredDialog(load) {
    /** @type {ReturnType<typeof load> | null} */
    let download = null;
    let wanted = false;
    // Tras un fallo se olvida la descarga, para que el siguiente intento la repita.
    const fetchDialog = () => (download ??= load().catch((error) => {
        download = null;
        throw error;
    }));

    const dialog = shallowReactive({
        component: /** @type {import('vue').Component | null} */ (null),
        open: false,
        // Un fallo al adelantar la descarga no interrumpe: `show` la repite y avisa.
        prepare: () => void Promise.allSettled([fetchDialog()]),
        async show() {
            wanted = true;
            try {
                dialog.component = (await fetchDialog()).default;
            } catch {
                if (wanted) serverFailure.value = { title: 'No se pudo abrir', message: 'Revisa tu conexión y vuelve a probar, o recarga la página. Si tienes texto sin guardar, cópialo antes.', reload: true };
                wanted = false;
            }
            dialog.open = wanted;
        },
        close() {
            wanted = false;
            dialog.open = false;
        },
    });
    onScopeDispose(dialog.close);

    return dialog;
}
