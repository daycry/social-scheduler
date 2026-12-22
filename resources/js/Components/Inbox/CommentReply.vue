<script setup>
/** @import { InboxComment, SavedReply } from '@/types/inbox' */
import { ref, useId, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import FormField from '@/Components/FormField.vue';

/**
 * Respuesta pública a un comentario del inbox. Cada comentario tiene su formulario: el borrador, los errores y el envío no se mezclan
 * con los de otra caja abierta. La página guarda el borrador (`v-model:draft`), que se conserva al cerrar la caja o filtrar la bandeja
 * y se descarta al enviarlo.
 */
const props = defineProps({
    comment: { type: /** @type {import('vue').PropType<Pick<InboxComment, 'id' | 'author'>>} */ (Object), required: true },
    draft: { type: String, default: '' },
    // Función y no evento: si el comentario sale de la lista al responderlo, esta caja ya no existe y Vue no emitiría nada.
    discardDraft: { type: /** @type {import('vue').PropType<() => void>} */ (Function), required: true },
    busy: Boolean, // otra acción de la bandeja en curso: enviar ahora la interrumpiría
    savedReplies: { type: /** @type {import('vue').PropType<SavedReply[]>} */ (Array), required: true },
});
const emit = defineEmits(['save-text', 'update:draft']);

const open = ref(props.draft !== '');
const formId = useId();
// El servidor puede devolver errors.account, aunque la cuenta no es un campo editable.
const form = useForm(/** @type {{ text: string; account?: never }} */ ({ text: props.draft }));
watch(() => form.text, (text) => emit('update:draft', text));

const toggle = () => {
    open.value = !open.value;
    form.clearErrors();
};
const send = () =>
    form.post(route('inbox.reply', props.comment.id), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.text = '';
            props.discardDraft();
        },
    });
/** @param {Event} event */
const applySaved = (event) => {
    const select = event.currentTarget;
    if (!(select instanceof HTMLSelectElement)) return;
    const saved = props.savedReplies.find((reply) => reply.id === select.value);
    if (saved) form.text = saved.body;
};
</script>

<template>
    <div class="ms-8 space-y-2">
        <button
            type="button"
            class="btn btn-secondary text-xs"
            :aria-expanded="open"
            :aria-controls="open ? formId : undefined"
            data-testid="reply-toggle"
            @click="toggle"
            >Responder<span class="sr-only"> a {{ comment.author || 'Anónimo' }}</span></button
        >
        <form v-if="open" :id="formId" class="space-y-2" @submit.prevent="send">
            <FormField :error="form.errors.text" v-slot="{ control }">
                <label class="block">
                    <span class="sr-only">Respuesta a {{ comment.author || 'Anónimo' }}</span>
                    <textarea
                        v-bind="control"
                        v-model="form.text"
                        rows="2"
                        maxlength="2200"
                        required
                        class="field"
                        :readonly="form.processing"
                        placeholder="Escribe tu respuesta…"
                    ></textarea>
                </label>
            </FormField>
            <FormField :error="form.errors.account" />
            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" class="btn btn-primary" :disabled="busy">Enviar respuesta</button>
                <label v-if="savedReplies.length" class="flex items-center gap-1 text-xs">
                    <span class="text-foreground-muted">Respuesta guardada</span>
                    <select
                        class="field w-auto py-1 text-xs"
                        data-testid="saved-select"
                        :disabled="form.processing"
                        @change="applySaved"
                    >
                        <option value="">Elegir…</option>
                        <option v-for="r in savedReplies" :key="r.id" :value="r.id">{{ r.title }}</option>
                    </select>
                </label>
                <button
                    type="button"
                    class="text-xs underline"
                    data-testid="save-current"
                    :disabled="busy || !form.text.trim()"
                    @click="emit('save-text', form.text)"
                    >Guardar como respuesta</button
                >
            </div>
        </form>
    </div>
</template>
