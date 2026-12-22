<script setup>
import { computed, ref } from 'vue';
import AiSuggest from '@/Components/AiSuggest.vue';
import AiAdapt from '@/Components/Composer/AiAdapt.vue';
import SavedTextsMenu from '@/Components/Composer/SavedTextsMenu.vue';
import HashtagSuggestions from '@/Components/Composer/HashtagSuggestions.vue';
import { useDeferredDialog } from '@/Composables/useDeferredDialog';
import { useComposerContext } from '@/Composables/useComposer';
import { countHashtags } from '@/Composables/textCount';

/**
 * Barra de iconos del editor: emoji, textos guardados, hashtags sugeridos del histórico, enlace con UTM, IA (sugerir, retocar y adaptar a cada red) y recuento de hashtags. El emoji se inserta con `@emoji`
 * (lo recoge `TextSection` y lo pasa al cursor del `TextEditor`).
 */
const emit = defineEmits(['emoji', 'insert']);
const { brand, form, editable, selectedNetwork } = useComposerContext();
const emoji = useDeferredDialog(() => import('@/Components/Composer/EmojiPicker.vue'));
const emojiButton = ref(null);
const utm = useDeferredDialog(() => import('@/Components/Composer/UtmModal.vue'));
const utmButton = ref(null);
const hashtags = computed(() => countHashtags(form.text));
</script>

<template>
    <div
        v-if="editable"
        class="relative mt-2 flex flex-wrap items-start gap-2"
        role="toolbar"
        aria-label="Herramientas del editor"
        data-testid="editor-toolbar"
    >
        <div class="sm:relative">
            <button
                ref="emojiButton"
                type="button"
                class="btn btn-secondary"
                aria-haspopup="dialog"
                :aria-expanded="emoji.open"
                @pointerenter="emoji.prepare"
                @focus="emoji.prepare"
                @click="emoji.open ? emoji.close() : emoji.show()"
                ><span aria-hidden="true">🙂 </span>Insertar emoji</button
            >
            <component
                :is="emoji.component"
                v-if="emoji.component"
                :open="emoji.open"
                :trigger="emojiButton"
                @pick="(c) => emit('emoji', c)"
                @close="emoji.close"
            />
        </div>

        <div>
            <button
                ref="utmButton"
                type="button"
                class="btn btn-secondary"
                aria-haspopup="dialog"
                :aria-expanded="utm.open"
                data-testid="utm-open"
                @pointerenter="utm.prepare"
                @focus="utm.prepare"
                @click="utm.show"
                ><span aria-hidden="true">🔗 </span>Enlace con UTM</button
            >
            <component
                :is="utm.component"
                v-if="utm.component"
                :open="utm.open"
                :return-focus-to="utmButton"
                @insert="(u) => emit('insert', u)"
                @close="utm.close"
            />
        </div>

        <SavedTextsMenu @insert="(t) => emit('insert', t)" />

        <HashtagSuggestions @insert="(t, o) => emit('insert', t, o)" />

        <AiSuggest :brand-id="brand.id" :network="selectedNetwork" :text="form.text" @use="(t) => (form.text = t)" />

        <AiAdapt />

        <p class="ms-auto self-center text-xs text-foreground-muted" data-testid="hashtag-count" aria-live="polite"
            >{{ hashtags }} {{ hashtags === 1 ? 'hashtag' : 'hashtags' }}</p
        >
    </div>
</template>
