import { nextTick, onBeforeUnmount } from 'vue';
import { useComposerContext } from '@/Composables/useComposer';
import { padForInsert } from '@/Composables/textCount';

/**
 * Un `textarea` del compositor en el que se pueden insertar emojis, hashtags y textos guardados. `insertAtCursor` sustituye la
 * selección (o inserta en el cursor, que el navegador conserva aunque el foco esté en otro control) y deja el cursor detrás, sin
 * robar el foco. `activate` (al recibir el foco) lo convierte en el «campo activo», el destino de los menús de la barra.
 * @param {import('vue').Ref<HTMLTextAreaElement | null>} area
 * @param {(text: string) => void} write guarda el texto resultante
 */
export function useInsertableField(area, write) {
    const { registerField, unregisterField } = useComposerContext();
    /** @param {string} raw @param {{ pad?: boolean }} [options] */
    const insertAtCursor = async (raw, { pad = false } = {}) => {
        const el = area.value;
        if (!el) return;
        // Los offsets de la selección son sobre `el.value` (siempre LF), así que se calcula sobre ese mismo valor.
        const value = el.value;
        const start = el.selectionStart ?? value.length;
        const end = el.selectionEnd ?? start;
        const text = pad ? padForInsert(value, start, end, raw) : raw;
        write(value.slice(0, start) + text + value.slice(end));
        await nextTick();
        el.setSelectionRange(start + text.length, start + text.length);
    };
    const field = { insertAtCursor };
    onBeforeUnmount(() => unregisterField(field));

    return { insertAtCursor, activate: () => registerField(field) };
}
