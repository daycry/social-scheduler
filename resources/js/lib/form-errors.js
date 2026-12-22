import { nextTick } from 'vue';

/**
 * Muestra el mensaje general del grupo o el primer error de uno de sus elementos.
 * @param {Record<string, string | undefined>} errors
 * @param {string} field
 */
export function firstGroupError(errors, field) {
    return errors[field] || Object.entries(errors).find(([key]) => key.startsWith(`${field}.`))?.[1];
}

/**
 * Agrupa los errores por posición del lote enviado y por control de la publicación.
 * @param {Record<string, string | string[]>} errors
 */
export function planItemErrors(errors) {
    /** @type {Partial<Record<'item' | 'text' | 'scheduled_at' | 'account_ids', string[]>>[]} */
    const byItem = [];
    for (const [name, messages] of Object.entries(errors)) {
        const match = /^items\.(\d+)(?:\.([^.]+)(?:\..+)?)?$/.exec(name);
        if (!match) continue;
        const [, position, key] = match;
        const field = key === 'text' || key === 'scheduled_at' || key === 'account_ids' ? key : 'item';
        const item = (byItem[Number(position)] ??= {});
        (item[field] ??= []).push(...[messages].flat());
    }
    return byItem;
}

/**
 * Espera al render de Inertia antes de enfocar el primer error visible del formulario enviado.
 * @param {HTMLFormElement | null | undefined} form
 */
export async function focusFirstFormError(form) {
    await nextTick();
    /** @type {NodeListOf<HTMLElement> | undefined} */
    const invalid = form?.querySelectorAll('[aria-invalid="true"], [data-error-target="true"]');
    const first = [...(invalid ?? [])].find(
        (control) => control.getClientRects().length > 0 && !control.matches(':disabled'),
    );
    first?.focus();
}

/**
 * Conserva un destino de foco cuando se mueve o se elimina el bloque editado.
 * @param {HTMLElement | null | undefined} container Formulario o lista con los bloques (`data-block-index`).
 * @param {number} index
 * @param {string | number | null | undefined} direction
 */
export async function focusEditedBlock(container, index, direction) {
    await nextTick();
    const block = container?.querySelector(`[data-block-index="${index}"]`);
    const preferred = direction && block?.querySelector(`[data-block-shift="${direction}"]:not(:disabled)`);
    const other = direction && block?.querySelector('[data-block-shift]:not(:disabled)');
    /** @type {HTMLElement | null | undefined} */ (
        preferred || other || block || container?.querySelector('[data-add-block]:not(:disabled)')
    )?.focus();
}

/**
 * Conserva las claves locales de bloques nuevos al moverlos y mientras el servidor asigna sus IDs.
 * @template {object} T
 * @template Key
 * @param {(block: T) => Key} serverKey
 */
export function createBlockKey(serverKey) {
    /** @type {WeakMap<T, symbol>} */
    const local = new WeakMap();
    /** @param {T} block */
    return (block) => {
        // Un bloque nuevo conserva su clave al recibir la del servidor: cambiarla lo volvería a pintar y perdería el foco.
        const key = local.get(block) ?? serverKey(block);
        if (key != null) return key;
        local.set(block, Symbol());
        return local.get(block);
    };
}
