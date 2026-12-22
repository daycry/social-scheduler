import { computed, nextTick, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { useConfirm } from './useConfirm.js';

/**
 * Formulario en línea sobre una lista: el mismo formulario crea y edita, y cada elemento se puede eliminar.
 * Abrir otro elemento con cambios sin guardar pregunta antes; al guardar, o al eliminar lo que se edita, queda vacío para crear.
 *
 * @template {import('@inertiajs/core').FormDataType<Fields>} Fields
 * @template {{id: string}} Item
 * @param {{
 *   defaults: () => Fields,
 *   values: (item: Item) => Fields,
 *   payload?: (data: Fields, editing: string | null) => object,
 *   urls: { store: () => string, update: (id: string) => string, destroy: (id: string) => string },
 *   removal: (item: Item) => import('./useConfirm.js').ConfirmOptions,
 *   locked?: import('vue').Ref<boolean>,
 *   onReset?: () => void,
 * }} options `locked` bloquea las acciones mientras la pantalla hace otra cosa, como cambiar de marca.
 */
export function useCrudForm({ defaults, values, payload = (data) => data, urls, removal, locked, onReset }) {
    const ask = useConfirm();
    const form = useForm(defaults());
    const editing = ref(/** @type {string | null} */ (null));
    const removing = ref(false);
    const firstField = ref(/** @type {HTMLElement | null} */ (null));
    const busy = computed(() => form.processing || removing.value || Boolean(locked?.value));

    /** @param {string | null} id @param {Fields} data */
    function open(id, data) {
        editing.value = id;
        form.defaults(data);
        form.reset();
        form.clearErrors();
        onReset?.();
    }
    const reset = () => open(null, defaults());

    /** @param {Item} item */
    async function edit(item) {
        if (busy.value) return;
        if (form.isDirty && !(await ask('¿Descartar los cambios pendientes del formulario?'))) return;
        open(item.id, values(item));
        await nextTick();
        firstField.value?.focus();
    }

    function submit() {
        if (busy.value) return;
        const id = editing.value;
        form.transform((data) => payload(data, id));
        const options = { preserveScroll: true, onSuccess: reset };
        if (id === null) form.post(urls.store(), options);
        else form.put(urls.update(id), options);
    }

    /** @param {Item} item */
    async function remove(item) {
        if (busy.value || !(await ask(removal(item)))) return;
        router.delete(urls.destroy(item.id), {
            preserveScroll: true,
            onStart: () => {
                removing.value = true;
            },
            onFinish: () => {
                removing.value = false;
            },
            onSuccess: () => {
                if (editing.value === item.id) reset();
            },
        });
    }

    return { form, editing, busy, firstField, reset, edit, submit, remove };
}
