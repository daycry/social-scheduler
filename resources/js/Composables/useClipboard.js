import { ref } from 'vue';

/** Copia al portapapeles y dice qué se ha copiado (`copied`) o qué no se ha podido copiar (`failed`), según la clave indicada. */
export function useClipboard() {
    const copied = ref(/** @type {string | null} */ (null));
    const failed = ref(/** @type {string | null} */ (null));

    /** @param {string} text @param {string} key */
    async function copy(text, key) {
        copied.value = failed.value = null;
        try {
            await navigator.clipboard.writeText(text);
            copied.value = key;
        } catch {
            failed.value = key;
        }
    }

    return { copied, failed, copy };
}
