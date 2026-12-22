<script setup>
/** @import { InboxComment, InboxNote } from '@/types/inbox' */
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import FormField from '@/Components/FormField.vue';
import { createDateFormatter } from '@/lib/format';
import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();

/**
 * Notas internas de un comentario del inbox (C-04d): texto plano, hasta `noteMax` caracteres. Solo las ve el equipo:
 * no se envían a la red. Orden cronológico (la más antigua arriba), con alta y borrado.
 */
const props = defineProps({
    comment: { type: /** @type {import('vue').PropType<Pick<InboxComment, 'id' | 'author' | 'notes'>>} */ (Object), required: true },
    noteMax: { type: Number, default: 2000 },
    busy: Boolean, // otra acción de la bandeja en curso
    timezone: { type: /** @type {import('vue').PropType<string | null>} */ (String), default: null },
});

const open = ref(false);
const form = useForm({ body: '' });
// El contador y el límite cuentan code points, igual que `max:` del servidor; `maxlength` (UTF-16) los desalinearía con emojis.
const length = computed(() => [...form.body].length);
const tooLong = computed(() => length.value > props.noteMax);
const fmt = computed(() => createDateFormatter(props.timezone, { dateStyle: 'medium', timeStyle: 'short' }));

const toggle = () => {
    open.value = !open.value;
    form.reset();
    form.clearErrors();
};
const add = () =>
    form.post(route('inbox.notes.store', props.comment.id), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            open.value = false;
        },
    });
/** @param {InboxNote} note */
const remove = async (note) => {
    if (await ask({ message: '¿Eliminar esta nota interna?', confirmLabel: 'Eliminar nota' })) {
        router.delete(route('inbox.notes.destroy', note.id), { preserveScroll: true });
    }
};
</script>

<template>
    <div class="ms-8 space-y-2" :data-testid="`comment-notes-${comment.id}`">
        <ul
            v-if="comment.notes.length"
            class="space-y-1 border-s-2 border-warning-panel-border ps-3"
            :aria-label="`Notas internas de ${comment.author || 'Anónimo'}`"
        >
            <li
                v-for="n in comment.notes"
                :key="n.id"
                class="flex items-start justify-between gap-3 text-foreground-secondary"
                data-testid="comment-note"
            >
                <span class="min-w-0">
                    <span class="text-xs text-warning-ink">Nota interna · {{ fmt(n.at) }}</span
                    ><br />
                    <span class="whitespace-pre-line wrap-break-word">{{ n.body }}</span>
                </span>
                <button
                    type="button"
                    class="shrink-0 text-xs text-danger underline"
                    data-testid="comment-note-delete"
                    :disabled="busy"
                    @click="remove(n)"
                >
                    Eliminar<span class="sr-only"> la nota «{{ n.body }}»</span>
                </button>
            </li>
        </ul>

        <button
            type="button"
            class="text-xs underline"
            :aria-expanded="open"
            data-testid="comment-note-toggle"
            @click="toggle"
        >
            {{ open ? 'Cancelar nota' : 'Añadir nota interna'
            }}<span class="sr-only"> al comentario de {{ comment.author || 'Anónimo' }}</span>
        </button>

        <form v-if="open" class="space-y-2" @submit.prevent="add">
            <FormField :error="form.errors.body" v-slot="{ control }">
                <label class="block">
                    <span class="sr-only">Nota interna</span>
                    <textarea
                        v-bind="control"
                        v-model="form.body"
                        rows="2"
                        required
                        class="field"
                        :readonly="form.processing"
                        placeholder="Solo la ve tu equipo; no se publica…"
                        data-testid="comment-note-input"
                    ></textarea>
                </label>
                <p
                    class="text-xs"
                    :class="tooLong ? 'text-danger' : 'text-foreground-muted'"
                    :role="tooLong ? 'alert' : undefined"
                    >{{ length }} / {{ noteMax }} caracteres<span v-if="tooLong"> · la nota es demasiado larga</span></p
                >
            </FormField>
            <button
                type="submit"
                class="btn btn-primary"
                :disabled="busy || tooLong || !form.body.trim()"
                data-testid="comment-note-save"
                >Guardar nota</button
            >
        </form>
    </div>
</template>
