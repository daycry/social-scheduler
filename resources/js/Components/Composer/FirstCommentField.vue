<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import InputLabel from '@/Components/InputLabel.vue';
import { useComposerContext } from '@/Composables/useComposer';
import { padForInsert } from '@/Composables/textCount';
import { countText } from '@/Composables/textLength';

/**
 * Primer comentario de un destino (C-01b): se publica como comentario propio justo después de la publicación. Solo en los tipos que
 * lo admiten (`firstCommentMax`); no en TikTok ni en Stories. Es un «campo activo» más para insertar textos guardados.
 * En YouTube necesita el permiso `youtube.force-ssl`: sin él se desactiva y se pide reconectar el canal.
 */
const props = defineProps({ account: { type: Object, required: true } });
const { brand, editable, targetFor, firstCommentMax, limits, registerField, unregisterField } = useComposerContext();

const target = computed(() => targetFor(props.account.id));
const max = computed(() => (target.value ? (firstCommentMax.value[target.value.content_type] ?? null) : null));
// Cuenta como el texto de esa red (grafemas en Bluesky, regla de Threads), igual que el servidor.
const length = computed(() => countText(target.value?.first_comment ?? '', limits.value?.[target.value?.content_type]?.count));
const over = computed(() => max.value !== null && length.value > max.value);
const blocked = computed(() => props.account.can_comment === false);
const area = ref(null);
const id = computed(() => `first-comment-${props.account.id}`);

const insertAtCursor = async (raw, { pad = false } = {}) => {
    const el = area.value;
    if (!el || !target.value) return;
    const value = el.value;
    const start = el.selectionStart ?? value.length;
    const end = el.selectionEnd ?? start;
    const text = pad ? padForInsert(value, start, end, raw) : raw;
    target.value.first_comment = value.slice(0, start) + text + value.slice(end);
    await nextTick();
    el.setSelectionRange(start + text.length, start + text.length);
};
const self = { insertAtCursor };
onBeforeUnmount(() => unregisterField(self));
</script>

<template>
    <div v-if="target && max !== null" class="space-y-1" data-testid="first-comment">
        <InputLabel :for="id" value="Primer comentario (opcional)" />
        <p :id="`${id}-hint`" class="text-xs text-foreground-muted"
            >Se publica como comentario de la cuenta justo después de publicar. No se guarda en las plantillas.</p
        >
        <p
            v-if="blocked"
            class="rounded border border-warning-panel-border bg-warning-soft p-2 text-xs text-warning-ink"
            role="status"
            data-testid="first-comment-reconnect"
        >
            <template v-if="account.comment_note">{{ account.comment_note }}</template>
            <template v-else
                >Reconecta el canal para comentar: la conexión actual no tiene el permiso de comentarios. En Conexiones,
                pulsa «+ Conectar» en la tarjeta de YouTube.
                <Link :href="route('brands.connections.index', brand.id)" class="link">Ir a conexiones</Link></template
            >
        </p>
        <textarea
            :id="id"
            ref="area"
            v-model="target.first_comment"
            :disabled="!editable || blocked"
            rows="3"
            class="field mt-1 resize-y"
            :aria-describedby="`${id}-hint ${id}-count`"
            :aria-invalid="over ? 'true' : undefined"
            @focus="registerField(self)"
        ></textarea>
        <p
            :id="`${id}-count`"
            class="text-right text-xs"
            :class="over ? 'font-medium text-danger' : 'text-foreground-muted'"
            aria-live="polite"
            data-testid="first-comment-count"
        >
            {{ length }} / {{ max }}<template v-if="over"> · supera el máximo de {{ account.network_label }}</template>
        </p>
    </div>
</template>
